<?php

namespace Drupal\mna_offers\Import;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mna_offers\LegacyExpirationParser;
use Drupal\mna_offers\OfferClock;
use Drupal\mna_offers\Site\ComponentAdapterInterface;

/**
 * Moves offers that live inside pages into Content › Offers, and back.
 *
 * Importing a page copies each of its coupons (or eXo Offer components) into
 * an offer, then swaps the run of components on the page for one placement
 * that shows those offers. The page is saved as a new revision and the
 * originals are copied rather than moved, so what visitors see is unchanged
 * and "Return offers to this page" can always put components back.
 */
class OfferImporter {

  use StringTranslationTrait;

  /**
   * Words in a page title or path that suggest it is an offers page.
   */
  const OFFER_WORDS = '/offer|coupon|special|deal|discount|promo|rebate|saving|financ/i';

  /**
   * Words that mark a page as a demo or test page.
   */
  const DEMO_WORDS = '/demo|test|sample|styleguide|style-guide|cloned/i';

  /**
   * Constructs the importer.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ComponentAdapterInterface $adapter,
    protected LegacyExpirationParser $parser,
    protected OfferClock $clock,
    protected KeyValueFactoryInterface $keyValue,
    protected AccountProxyInterface $currentUser,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected Connection $database,
    protected TimeInterface $time,
  ) {}

  /**
   * Describes what importing each page would do, without changing anything.
   *
   * @return array
   *   Keyed by node id. Each page has 'nid', 'title', 'url', 'published',
   *   'suggested', 'placements' (number of runs) and 'items'.
   */
  public function plan(): array {
    $today = $this->clock->today();
    $plan = [];
    $seen = [];
    foreach ($this->adapter->findImportablePages() as $nid => $page) {
      /** @var \Drupal\node\NodeInterface $node */
      $node = $page['node'];
      $items = [];
      foreach ($page['runs'] as $run) {
        foreach ($run as $component) {
          $item = $this->planItem($component, $today);
          $share = $this->adapter->fingerprint($component) . ':' . $item['outcome'];
          $item['duplicate_of'] = count($run) === 1 ? ($seen[$share] ?? NULL) : NULL;
          if (count($run) === 1) {
            $seen[$share] ??= $node->label();
          }
          $items[] = $item;
        }
      }
      $haystack = $node->label() . ' ' . $node->toUrl()->toString();
      $plan[$nid] = [
        'nid' => (int) $nid,
        'title' => $node->label(),
        'url' => $node->toUrl()->toString(),
        'published' => $node->isPublished(),
        'suggested' => $node->isPublished() && preg_match(self::OFFER_WORDS, $haystack) && !preg_match(self::DEMO_WORDS, $haystack),
        'placements' => count($page['runs']),
        'items' => $items,
      ];
    }
    return $plan;
  }

  /**
   * Decides what happens to one component when its page is imported.
   *
   * @return array
   *   An item with 'key', 'title', 'expiration', 'end_date' and 'outcome',
   *   where outcome is one of:
   *   - 'hidden': unpublished on the page today, so stays hidden.
   *   - 'show': no end date.
   *   - 'ends': shows until a readable end date still to come.
   *   - 'assumed': as 'ends', but the year had to be inferred.
   *   - 'expired': the date has passed; it keeps showing unless taken down.
   *   - 'check': a line was printed but no date could be read from it.
   */
  public function planItem(ContentEntityInterface $component, ?string $today = NULL): array {
    $today = $today ?: $this->clock->today();
    $raw = $this->adapter->expirationText($component);
    $parsed = ['date' => NULL, 'confidence' => 'none', 'reason' => 'empty'];
    if ($raw !== NULL && trim($raw) !== '') {
      $parsed = $this->parser->parse($raw, $this->writtenAt($component));
    }

    // No expiry line: the end may still be stated in the description.
    $from_description = NULL;
    if ($raw === NULL || trim($raw) === '') {
      $description = $this->adapter->descriptionText($component);
      $found = $description !== NULL ? $this->parser->findInText($description, $this->writtenAt($component)) : NULL;
      if ($found) {
        $parsed = $found;
        $from_description = $found['sentence'];
      }
    }

    $published = !$component instanceof EntityPublishedInterface || $component->isPublished();
    if (!$published) {
      $outcome = 'hidden';
    }
    elseif (($raw === NULL || trim($raw) === '') && $from_description === NULL) {
      $outcome = 'show';
    }
    elseif ($parsed['date'] === NULL) {
      $outcome = 'check';
    }
    elseif ($parsed['date'] < $today) {
      $outcome = 'expired';
    }
    elseif ($parsed['confidence'] === 'inferred_year') {
      $outcome = 'assumed';
    }
    else {
      $outcome = 'ends';
    }

    return [
      'key' => $component->getEntityTypeId() . ':' . $component->id(),
      'title' => $this->adapter->componentLabel($component),
      'expiration' => $raw ?? $from_description,
      'from_description' => $from_description !== NULL,
      'end_date' => $parsed['date'],
      'outcome' => $outcome,
    ];
  }

  /**
   * Imports one page.
   *
   * @param int $nid
   *   The node id.
   * @param array $options
   *   - take_down: Item keys of offers whose printed date has passed that
   *     should come down now. Any not listed keep showing, as they do today.
   *   - combine: Whether identical offers share one offer across pages.
   * @param array $fingerprints
   *   Offer ids already created in this import, keyed by their content and how
   *   they show. Updated in place so later pages can share them.
   *
   * @return array
   *   The import record.
   */
  public function importPage(int $nid, array $options, array &$fingerprints = []): array {
    $options += ['take_down' => [], 'combine' => TRUE];
    /** @var \Drupal\node\NodeInterface $node */
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node) {
      throw new \InvalidArgumentException("Node $nid does not exist.");
    }
    $offer_storage = $this->entityTypeManager->getStorage('mna_offer');
    $today = $this->clock->today();
    $record = [
      'nid' => $nid,
      'title' => $node->label(),
      'time' => $this->time->getRequestTime(),
      'uid' => (int) $this->currentUser->id(),
      'placements' => [],
      'created' => [],
    ];

    $transaction = $this->database->startTransaction();
    try {
      $this->adapter->replaceRunsWithPlacements($node, function (array $components, string $placement) use (&$record, &$fingerprints, $options, $offer_storage, $today) {
        $record['placements'][$placement] = [];
        foreach (array_values($components) as $position => $component) {
          $item = $this->planItem($component, $today);
          $taken_down = in_array($item['key'], $options['take_down'], TRUE);
          // Shared only with an offer that also shows the same way: the same
          // words are not the same offer if one copy is hidden or taken down.
          $fingerprint = $this->adapter->fingerprint($component) . ':' . $item['outcome'] . ($taken_down ? ':down' : '');
          // Only a spot holding a single offer can share one: an offer has one
          // weight, so sharing it between two multi-offer spots could reorder
          // one of those pages.
          $alone = count($components) === 1;
          if ($options['combine'] && $alone && isset($fingerprints[$fingerprint]) && ($existing = $offer_storage->load($fingerprints[$fingerprint]))) {
            /** @var \Drupal\mna_offers\Entity\OfferInterface $existing */
            $existing->get('slots')->appendItem($placement);
            $existing->importing = TRUE;
            $existing->setNewRevision(TRUE);
            $existing->setRevisionLogMessage($this->note($this->t('Also shown on @page by the import.', ['@page' => $record['title']])));
            $existing->save();
            $record['placements'][$placement][] = (int) $existing->id();
            continue;
          }

          $values = [
            'slots' => [$placement],
            'weight' => $position,
            'status' => $item['outcome'] !== 'hidden',
            'source' => $item['key'],
            'revision_log' => $this->note($this->t('Imported from @page.', ['@page' => $record['title']])),
          ];
          switch ($item['outcome']) {
            case 'ends':
              $values['end_date'] = $item['end_date'];
              if ($item['from_description']) {
                $values['review_note'] = $this->note($this->t('The end date was read from the description ("@text"). If you change the end date, change the description to match.', ['@text' => $this->quote($item['expiration'])]));
              }
              break;

            case 'assumed':
              $values['end_date'] = $item['end_date'];
              $values['review_note'] = $this->note($this->t('"@text" has no year, so @date was assumed. Check the end date.', [
                '@text' => $this->quote($item['expiration']),
                '@date' => $item['end_date'],
              ]));
              break;

            case 'expired':
              // Migrating never changes what visitors see unless someone asks
              // it to: an offer on the page today stays on the page.
              if ($taken_down) {
                $values['end_date'] = $item['end_date'];
              }
              else {
                $values['review_note'] = $this->note($this->t('Its date (@text) has passed, but it was on the page, so it keeps showing. Give it new dates or turn it off.', ['@text' => $this->quote($item['expiration'])]));
              }
              break;

            case 'check':
              $values['review_note'] = $this->note($this->t('No date could be read from "@text", so it keeps showing. Set an end date if it has one.', ['@text' => $this->quote($item['expiration'])]));
              break;
          }

          $offer = $offer_storage->create($values);
          /** @var \Drupal\mna_offers\Entity\Offer $offer */
          $offer->importing = TRUE;
          $copy = $this->adapter->duplicateComponent($component);
          // Whether it shows is the offer's to decide from now on, so "Turn
          // on" must be all it takes to bring a hidden one back.
          if ($copy instanceof EntityPublishedInterface) {
            $copy->setPublished();
          }
          $this->adapter->saveComponent($copy, $offer);
          $offer->save();

          $record['created'][] = (int) $offer->id();
          $record['placements'][$placement][] = (int) $offer->id();
          if ($alone) {
            $fingerprints[$fingerprint] = (int) $offer->id();
          }
        }
      });
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);

    // A page migrated again, after someone typed a new coupon into it, keeps
    // the spots from its first migration so they can still be returned.
    if ($previous = $this->records()->get((string) $nid)) {
      $record['placements'] += $previous['placements'];
      $record['created'] = array_merge($previous['created'], $record['created']);
    }
    $this->records()->set((string) $nid, $record);
    $this->cacheTagsInvalidator->invalidateTags(['mna_offer_list']);
    return $record;
  }

  /**
   * Puts a page's offers back on it as ordinary components.
   *
   * Uses each offer as it is now, so any edits made since the import go back
   * onto the page; one not showing today goes back unpublished. Offers the
   * import created are deleted once no other page shows them; offers added by
   * hand are kept, just no longer placed there. A spot no longer on the page
   * keeps its offers, so nothing is deleted that was not put back.
   *
   * @return int
   *   The number of placements returned.
   */
  public function returnPage(int $nid): int {
    $record = $this->records()->get((string) $nid);
    /** @var \Drupal\node\NodeInterface $node */
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$record || !$node) {
      return 0;
    }
    $storage = $this->entityTypeManager->getStorage('mna_offer');
    $offers_by_placement = [];
    foreach (array_keys($record['placements']) as $placement) {
      $ids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('slots', $placement)
        ->sort('weight')
        ->sort('id')
        ->execute();
      $offers_by_placement[$placement] = $ids ? array_values($storage->loadMultiple($ids)) : [];
    }

    $transaction = $this->database->startTransaction();
    try {
      $returned = $this->adapter->returnPlacementsToPage($node, $offers_by_placement);
      foreach (array_intersect_key($offers_by_placement, array_flip($returned)) as $placement => $offers) {
        foreach ($offers as $offer) {
          /** @var \Drupal\mna_offers\Entity\Offer $offer */
          $remaining = array_values(array_diff($offer->getSlots(), [$placement]));
          if (!$remaining && !$offer->get('source')->isEmpty()) {
            $offer->delete();
            continue;
          }
          $offer->set('slots', $remaining);
          $offer->importing = TRUE;
          $offer->save();
        }
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);

    $this->records()->delete((string) $nid);
    $this->cacheTagsInvalidator->invalidateTags(['mna_offer_list']);
    return count($returned);
  }

  /**
   * Returns the record of every page imported so far, newest first.
   */
  public function importedPages(): array {
    $records = $this->records()->getAll();
    uasort($records, fn($a, $b) => $b['time'] <=> $a['time']);
    return $records;
  }

  /**
   * Batch operation: imports one page.
   */
  public static function batchImport(int $nid, array $options, &$context): void {
    $fingerprints = $context['results']['fingerprints'] ?? [];
    /** @var static $importer */
    $importer = \Drupal::service('mna_offers.importer');
    $record = $importer->importPage($nid, $options, $fingerprints);
    $context['results']['fingerprints'] = $fingerprints;
    $context['results']['pages'][] = $record['title'];
    $context['results']['created'] = ($context['results']['created'] ?? 0) + count($record['created']);
    $context['message'] = t('Migrated @page', ['@page' => $record['title']]);
  }

  /**
   * Batch finished callback.
   */
  public static function batchFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('The migration stopped partway. Pages migrated before the problem are listed under "Already migrated" and can be returned.'));
      return;
    }
    $pages = count($results['pages'] ?? []);
    $offers = $results['created'] ?? 0;
    $messenger->addStatus(t('Migrated @pages into @offers. They are now scheduled from Content › Offers.', [
      '@pages' => \Drupal::translation()->formatPlural($pages, '1 page', '@count pages'),
      '@offers' => \Drupal::translation()->formatPlural($offers, '1 offer', '@count offers'),
    ]));
  }

  /**
   * Returns a timestamp for when a component's text was last written.
   */
  protected function writtenAt(ContentEntityInterface $component): ?int {
    foreach (['changed', 'created', 'revision_created'] as $field) {
      if ($component->hasField($field) && !$component->get($field)->isEmpty()) {
        return (int) $component->get($field)->value;
      }
    }
    return NULL;
  }

  /**
   * Returns a message for storing as plain text.
   *
   * Notes and revision logs quote the dealer's own wording, which t() would
   * HTML-escape, and every screen escapes it again when printing it.
   */
  protected function note(TranslatableMarkup $message): string {
    return html_entity_decode((string) $message, ENT_QUOTES | ENT_HTML5);
  }

  /**
   * Shortens the dealer's wording for quoting in a note.
   */
  protected function quote(string $text): string {
    return Unicode::truncate(trim($text), 100, TRUE, TRUE);
  }

  /**
   * The key/value collection holding import records.
   */
  protected function records() {
    return $this->keyValue->get('mna_offers.import');
  }

}
