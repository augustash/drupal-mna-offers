<?php

namespace Drupal\mna_offers\Site;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Offers on the Paragraphs dealer sites.
 *
 * An offer's content is a `coupon` paragraph, rendered through the theme's own
 * paragraph--coupon template. Offers appear on a page wherever a fieldless
 * "Offers" paragraph (mna_offers_slot) sits, and that paragraph can live
 * anywhere a coupon could: straight in a page body, or inside a Coupons or
 * Text with Coupons section.
 */
class ParagraphCouponAdapter extends ComponentAdapterBase implements TrustedCallbackInterface {

  const COUPON = 'coupon';

  const SLOT = 'mna_offers_slot';

  /**
   * How deep to look for coupons nested in section paragraphs.
   */
  const MAX_DEPTH = 4;

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'paragraphs';
  }

  /**
   * {@inheritdoc}
   */
  public function isSupported(): bool {
    return $this->moduleHandler->moduleExists('paragraphs')
      && $this->entityTypeManager->getStorage('paragraphs_type')->load(self::COUPON) !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function componentName(): string {
    return (string) $this->t('coupon');
  }

  /**
   * {@inheritdoc}
   */
  public function componentLabel(ContentEntityInterface $component): string {
    foreach (['field_title', 'field_call_to_action', 'field_subtitle'] as $field) {
      if ($component->hasField($field) && !$component->get($field)->isEmpty()) {
        $text = trim(strip_tags((string) $component->get($field)->value));
        if ($text !== '') {
          return $text;
        }
      }
    }
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function createComponent(): ContentEntityInterface {
    return $this->entityTypeManager->getStorage('paragraph')->create(['type' => self::COUPON]);
  }

  /**
   * {@inheritdoc}
   */
  protected function isContentField(string $field_name): bool {
    return str_starts_with($field_name, 'field_');
  }

  /**
   * {@inheritdoc}
   */
  protected function managedFields(): array {
    // The printed expiry line is written from the end date, so editors set the
    // date once instead of keeping two copies of it in step.
    return ['field_expiration'];
  }

  /**
   * {@inheritdoc}
   */
  public function saveComponent(ContentEntityInterface $component, OfferInterface $offer): void {
    // Saved through the offer's entity_reference_revisions field, which also
    // records the offer as the paragraph's parent.
    /** @var \Drupal\paragraphs\ParagraphInterface $component */
    $component->setNeedsSave(TRUE);
    $offer->set('component', $component);
  }

  /**
   * {@inheritdoc}
   */
  public function applyEndDate(OfferInterface $offer, ?string $previous_end_date): void {
    $component = $offer->getComponent();
    if (!$component instanceof ParagraphInterface || !$component->hasField('field_expiration')) {
      return;
    }
    $current = $component->get('field_expiration')->value;
    $new = $this->expirationText->rewrite($current, $offer->getEndDate(), $this->defaultExpirationPrefix(), $this->time->getRequestTime());
    if ($new !== $current) {
      $component->set('field_expiration', $new);
      $component->setNeedsSave(TRUE);
    }
  }

  /**
   * {@inheritdoc}
   *
   * The wording the dealer already uses most, so an offer given its first end
   * date reads like the rest of the site's offers: "Ends", "Offer ends" or
   * "Expires". There is no setting for it because these sites lock their
   * configuration against web edits.
   */
  protected function defaultExpirationPrefix(): string {
    $counts = [];
    $storage = $this->entityTypeManager->getStorage('mna_offer');
    $ids = $storage->getQuery()->accessCheck(FALSE)->range(0, 200)->execute();
    foreach ($ids ? $storage->loadMultiple($ids) : [] as $offer) {
      /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
      $component = $offer->getComponent();
      $prefix = $component ? $this->expirationText->prefix($this->expirationText($component), $this->time->getRequestTime()) : NULL;
      if ($prefix !== NULL && $prefix !== '') {
        $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
      }
    }
    if (!$counts) {
      return parent::defaultExpirationPrefix();
    }
    arsort($counts);
    return (string) array_key_first($counts);
  }

  /**
   * {@inheritdoc}
   */
  public function expirationText(ContentEntityInterface $component): ?string {
    if ($component->hasField('field_expiration') && !$component->get('field_expiration')->isEmpty()) {
      return (string) $component->get('field_expiration')->value;
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function hasExpirationLine(): bool {
    $fields = $this->entityFieldManager->getFieldDefinitions('paragraph', self::COUPON);
    return isset($fields['field_expiration']);
  }

  /**
   * {@inheritdoc}
   */
  public function renderOffer(OfferInterface $offer, ?NodeInterface $host = NULL, string $region = 'content'): array {
    $component = $offer->getComponent();
    if (!$component) {
      return [];
    }
    return $this->entityTypeManager->getViewBuilder('paragraph')->view($component, 'default');
  }

  /**
   * Swaps "Offers" paragraphs for the running offers, in memory, for display.
   *
   * Themes read a coupon field directly: one dealer theme adds
   * "with-2-coupons" to a Coupons section by counting its items, and lays the
   * coupons out by that class. Rendering offers inside a single Offers
   * paragraph would make that count 1. Putting each running offer's coupon in
   * the field in the placement's position makes every count, delta and
   * first/last check see exactly what it saw before migration. It happens in
   * hook_entity_prepare_view(), on a render-cache miss, and the build carries
   * the offer list's cache metadata.
   *
   * The change must never be saved, and the entity is the one in the static
   * cache, so anything that loads it later in the request gets this object.
   * The stored items are kept on it and restorePlacementItems() puts them
   * back once the entity has rendered, or before it is saved.
   *
   * @return bool
   *   TRUE if any field was expanded.
   */
  public function expandPlacementItems(ContentEntityInterface $entity, PlacementRenderer $renderer): bool {
    $expanded = FALSE;
    $stored = $entity->mnaOffersStored ?? [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $values = [];
      $has_slot = FALSE;
      foreach ($entity->get($name) as $item) {
        $paragraph = $item->entity;
        if ($paragraph instanceof ParagraphInterface && $paragraph->bundle() === self::SLOT) {
          $has_slot = TRUE;
          foreach ($renderer->activeOffers('p:' . $paragraph->uuid()) as $offer) {
            if ($component = $offer->getComponent()) {
              $values[] = ['entity' => $component];
            }
          }
          continue;
        }
        $values[] = $paragraph ? ['entity' => $paragraph] : $item->getValue();
      }
      if ($has_slot) {
        $stored[$name] ??= $entity->get($name)->getValue();
        $entity->get($name)->setValue($values);
        $expanded = TRUE;
      }
    }
    if ($expanded) {
      $entity->mnaOffersStored = $stored;
    }
    return $expanded;
  }

  /**
   * {@inheritdoc}
   *
   * The node's own Offers paragraphs are swapped as themes see them; ones
   * nested in a section are not, since the smart tokens read only the top
   * level.
   */
  public function withOffersInPlace(NodeInterface $node, PlacementRenderer $renderer, callable $callback): mixed {
    if (!$this->expandPlacementItems($node, $renderer)) {
      return NULL;
    }
    try {
      return $callback($node);
    }
    finally {
      static::restorePlacementItems($node);
    }
  }

  /**
   * Puts back the items expandPlacementItems() swapped out, if any.
   */
  public static function restorePlacementItems(ContentEntityInterface $entity): void {
    if (empty($entity->mnaOffersStored)) {
      return;
    }
    foreach ($entity->mnaOffersStored as $field_name => $items) {
      $entity->get($field_name)->setValue($items);
    }
    unset($entity->mnaOffersStored, $entity->mnaOffersExpanded);
  }

  /**
   * Post-render callback: an expanded entity is restored once it is drawn.
   *
   * Its own templates and preprocess have run by then, and so have those of
   * everything inside it.
   */
  public static function restoreAfterRender($markup, array $element) {
    if (($element['#mna_offers_entity'] ?? NULL) instanceof ContentEntityInterface) {
      static::restorePlacementItems($element['#mna_offers_entity']);
    }
    return $markup;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['restoreAfterRender'];
  }

  /**
   * {@inheritdoc}
   */
  public function placements(): array {
    $cid = 'mna_offers:placements:paragraphs';
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $found = [];
    foreach ($this->hostNodes([self::SLOT]) as $node) {
      $this->walk($node, fn(ParagraphInterface $p) => $p->bundle() === self::SLOT, NULL, FALSE, function (array $run) use (&$found, $node) {
        $found['p:' . $run[0]->uuid()] = ['node' => $node];
      });
    }
    $placements = $this->labelPlacements($found);
    $tags = ['node_list', 'paragraph_list', 'mna_offer_list'];
    $this->cache->set($cid, $placements, CacheBackendInterface::CACHE_PERMANENT, $tags);
    return $placements;
  }

  /**
   * {@inheritdoc}
   */
  public function findImportablePages(): array {
    $pages = [];
    foreach ($this->hostNodes([self::COUPON]) as $node) {
      $runs = [];
      $this->walk($node, fn(ParagraphInterface $p) => $p->bundle() === self::COUPON, NULL, TRUE, function (array $run) use (&$runs) {
        $runs[] = $run;
      });
      if ($runs) {
        $pages[$node->id()] = ['node' => $node, 'runs' => $runs];
      }
    }
    return $pages;
  }

  /**
   * {@inheritdoc}
   */
  public function replaceRunsWithPlacements(NodeInterface $node, callable $make_offers): array {
    $keys = [];
    $storage = $this->entityTypeManager->getStorage('paragraph');
    $changed = $this->walk($node, fn(ParagraphInterface $p) => $p->bundle() === self::COUPON, function (array $run) use ($storage, $make_offers, &$keys) {
      $slot = $storage->create(['type' => self::SLOT]);
      $key = 'p:' . $slot->uuid();
      $make_offers($run, $key);
      $keys[] = $key;
      return [$slot];
    }, TRUE);
    if ($changed) {
      $this->saveNewRevision($node, (string) $this->t('Offers moved to Content › Offers.'));
    }
    return $keys;
  }

  /**
   * {@inheritdoc}
   */
  public function returnPlacementsToPage(NodeInterface $node, array $offers_by_placement): array {
    $returned = [];
    $today = $this->clock->today();
    $changed = $this->walk($node, fn(ParagraphInterface $p) => $p->bundle() === self::SLOT && isset($offers_by_placement['p:' . $p->uuid()]), function (array $run) use ($offers_by_placement, $today, &$returned) {
      $key = 'p:' . $run[0]->uuid();
      $replacement = [];
      foreach ($offers_by_placement[$key] as $offer) {
        /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
        $copy = $this->duplicateComponent($offer->getComponent());
        if ($offer->getStatusLabel($today) !== 'live') {
          $copy->setUnpublished();
        }
        $replacement[] = $copy;
      }
      $returned[] = $key;
      return $replacement;
    }, FALSE);
    if ($changed) {
      $this->saveNewRevision($node, (string) $this->t('Offers returned to the page from Content › Offers.'));
    }
    return $returned;
  }

  /**
   * {@inheritdoc}
   */
  public function install(): array {
    $messages = [];
    $type_storage = $this->entityTypeManager->getStorage('paragraphs_type');
    if (!$type_storage->load(self::SLOT)) {
      $type_storage->create([
        'id' => self::SLOT,
        'label' => 'Offers',
        'description' => 'Shows the offers chosen for this spot at Content › Offers.',
      ])->save();
      $messages[] = (string) $this->t('Added the "Offers" paragraph type.');
    }

    // Wherever an editor may place a coupon by name, they may place offers.
    foreach ($this->entityTypeManager->getStorage('field_config')->loadMultiple() as $field) {
      /** @var \Drupal\field\FieldConfigInterface $field */
      if ($field->getType() !== 'entity_reference_revisions' || $field->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $handler = $field->getSetting('handler_settings') ?: [];
      $bundles = $handler['target_bundles'] ?? [];
      if (!empty($handler['negate']) || empty($bundles) || !isset($bundles[self::COUPON]) || isset($bundles[self::SLOT])) {
        continue;
      }
      $handler['target_bundles'][self::SLOT] = self::SLOT;
      if (isset($handler['target_bundles_drag_drop'])) {
        $weight = ($handler['target_bundles_drag_drop'][self::COUPON]['weight'] ?? 0) + 1;
        $handler['target_bundles_drag_drop'][self::SLOT] = ['enabled' => TRUE, 'weight' => $weight];
      }
      $field->setSetting('handler_settings', $handler);
      $field->save();
      $messages[] = (string) $this->t('Offers can now be placed in @field.', ['@field' => $field->id()]);
    }
    return $messages;
  }

  /**
   * {@inheritdoc}
   */
  public function notes(): array {
    $notes = parent::notes();
    if ($this->hasExpirationLine()) {
      $notes[] = [
        'type' => 'status',
        'message' => $this->t('Each offer prints an expiry line, written from its end date whenever the end date changes.'),
      ];
    }
    else {
      $notes[] = [
        'type' => 'status',
        'message' => $this->t("Coupons on this site have no expiry line, so visitors never see an offer's end date. The end date still takes the offer down on time."),
      ];
    }
    return $notes;
  }

  /**
   * Loads the nodes whose current revision uses paragraphs of given bundles.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Nodes, in id order.
   */
  protected function hostNodes(array $bundles): array {
    $storage = $this->entityTypeManager->getStorage('paragraph');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $bundles, 'IN')->execute();
    $nids = [];
    foreach (array_chunk($ids, 100) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $paragraph) {
        $root = $paragraph;
        for ($i = 0; $i <= self::MAX_DEPTH && $root instanceof ParagraphInterface; $i++) {
          $root = $root->getParentEntity();
        }
        if ($root instanceof NodeInterface) {
          $nids[$root->id()] = $root->id();
        }
      }
    }
    ksort($nids);
    return $nids ? $this->entityTypeManager->getStorage('node')->loadMultiple($nids) : [];
  }

  /**
   * Walks a host's paragraph fields in document order.
   *
   * Parent pointers on paragraphs outlive the content they came from, so a
   * coupon removed from a page years ago still names that page as its parent.
   * Walking down from the page's current revision is the only way to see what
   * a visitor actually gets.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   A node, or a section paragraph when recursing.
   * @param callable $match
   *   Returns TRUE for the paragraphs being looked for.
   * @param callable|null $replace
   *   Receives a run of matched paragraphs and returns what goes in its place.
   * @param bool $group
   *   Whether adjacent matches form one run, or each is its own run.
   * @param callable|null $visit
   *   Receives each run, without changing anything.
   * @param int $depth
   *   Current depth.
   *
   * @return bool
   *   TRUE if $replace changed anything.
   */
  protected function walk(ContentEntityInterface $host, callable $match, ?callable $replace, bool $group, ?callable $visit = NULL, int $depth = 0): bool {
    $changed = FALSE;
    foreach ($host->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $values = [];
      $run = [];
      $field_changed = FALSE;
      $flush = function () use (&$run, &$values, &$field_changed, $replace, $visit) {
        if (!$run) {
          return;
        }
        if ($visit) {
          $visit($run);
        }
        if ($replace) {
          foreach ($replace($run) as $entity) {
            $values[] = ['entity' => $entity];
          }
          $field_changed = TRUE;
        }
        else {
          foreach ($run as $entity) {
            $values[] = ['entity' => $entity];
          }
        }
        $run = [];
      };
      foreach ($host->get($name) as $item) {
        $paragraph = $item->entity;
        if (!$paragraph instanceof ParagraphInterface) {
          $flush();
          $values[] = $item->getValue();
          continue;
        }
        if ($match($paragraph)) {
          $run[] = $paragraph;
          if (!$group) {
            $flush();
          }
          continue;
        }
        $flush();
        if ($depth < self::MAX_DEPTH && $this->walk($paragraph, $match, $replace, $group, $visit, $depth + 1)) {
          $paragraph->setNeedsSave(TRUE);
          $field_changed = TRUE;
        }
        $values[] = ['entity' => $paragraph];
      }
      $flush();
      if ($field_changed) {
        $host->set($name, $values);
        $changed = TRUE;
      }
    }
    return $changed;
  }

  /**
   * Saves a node as a new revision with a log message.
   */
  protected function saveNewRevision(NodeInterface $node, string $message): void {
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($message);
    $node->setRevisionUserId($this->currentUser->id());
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->save();
  }

}
