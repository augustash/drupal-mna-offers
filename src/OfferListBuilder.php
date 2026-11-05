<?php

namespace Drupal\mna_offers;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Offers manager at /admin/content/offers.
 *
 * Built for dealer marketing staff rather than site builders. It answers the
 * questions they arrive with in order: what is up right now, what is coming,
 * what just ended, and where each one shows. The season strip across the top
 * shows the same thing as a picture, because offers are about dates.
 */
class OfferListBuilder extends EntityListBuilder {

  /**
   * Days of history the season strip shows before today.
   */
  const STRIP_BEFORE = 14;

  /**
   * Days ahead the season strip shows after today.
   */
  const STRIP_AFTER = 70;

  /**
   * Render metadata gathered while building rows.
   */
  protected BubbleableMetadata $metadata;

  /**
   * Constructs the list builder.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected DateFormatterInterface $dateFormatter,
    protected OfferClock $clock,
    protected ComponentAdapterInterface $adapter,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('date.formatter'),
      $container->get('mna_offers.clock'),
      $container->get('mna_offers.adapter'),
      $container->get('file_url_generator'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function load() {
    $ids = $this->getStorage()->getQuery()->accessCheck(TRUE)->sort('weight')->sort('id')->execute();
    return $this->storage->loadMultiple($ids);
  }

  /**
   * {@inheritdoc}
   */
  public function render() {
    $today = $this->clock->today();
    $placements = $this->adapter->placements();
    $groups = [
      'live' => ['title' => $this->t('Showing now'), 'offers' => []],
      'scheduled' => ['title' => $this->t('Coming up'), 'offers' => []],
      'expired' => ['title' => $this->t('Ended'), 'offers' => []],
      'unpublished' => ['title' => $this->t('Turned off'), 'offers' => []],
    ];
    $strip = [];
    $this->metadata = new BubbleableMetadata();

    foreach ($this->load() as $offer) {
      /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
      $status = $offer->getStatusLabel($today);
      $row = $this->offerRow($offer, $status, $today, $placements);
      $groups[$status]['offers'][] = $row;
      if ($bar = $this->stripBar($offer, $status, $today)) {
        $strip[] = $bar + ['title' => $row['title'], 'edit_url' => $row['edit_url']];
      }
    }

    // Soonest ending first while live, soonest starting first when scheduled,
    // most recently ended first once over: the next thing to act on leads.
    usort($groups['live']['offers'], fn($a, $b) => [
      $a['end'] ?? '9999',
      $a['weight'],
    ] <=> [
      $b['end'] ?? '9999',
      $b['weight'],
    ]);
    usort($groups['scheduled']['offers'], fn($a, $b) => [$a['start'], $a['weight']] <=> [$b['start'], $b['weight']]);
    usort($groups['expired']['offers'], fn($a, $b) => $b['end'] <=> $a['end']);

    $build = [
      '#theme' => 'mna_offers_manager',
      '#summary' => $this->summary($groups, $today),
      '#strip' => $strip ? [
        'bars' => $strip,
        'months' => $this->stripMonths($today),
        'today' => $this->stripPosition($today, $today),
      ] : NULL,
      '#groups' => array_filter($groups, fn($group) => $group['offers']),
      '#add_url' => Url::fromRoute('entity.mna_offer.add_form')->toString(),
      '#setup' => $this->setupNotice(),
      '#attached' => ['library' => ['mna_offers/manager']],
      '#cache' => [
        'tags' => ['mna_offer_list', 'node_list'],
        'contexts' => ['user.permissions'],
        'max-age' => $this->clock->secondsUntilMidnight(),
      ],
    ];
    BubbleableMetadata::createFromRenderArray($build)->merge($this->metadata)->applyTo($build);
    return $build;
  }

  /**
   * Builds the template variables for one offer.
   */
  protected function offerRow(OfferInterface $offer, string $status, string $today, array $placements): array {
    $component = $offer->getComponent();
    $image = $component ? $this->adapter->componentImage($component) : NULL;
    $where = [];
    foreach ($offer->getSlots() as $key) {
      if (isset($placements[$key])) {
        $where[] = ['label' => $placements[$key]['label'], 'url' => $placements[$key]['url']];
      }
    }
    // Collected with its metadata: the link's CSRF token is a placeholder that
    // is only filled in, per session, if the placeholder travels with it.
    $toggle = Url::fromRoute('mna_offers.toggle', ['mna_offer' => $offer->id()])->toString(TRUE);
    $this->metadata = $this->metadata->merge(BubbleableMetadata::createFromObject($toggle));
    return [
      'title' => $offer->label(),
      'status' => $status,
      'start' => $offer->getStartDate(),
      'end' => $offer->getEndDate(),
      'weight' => (int) $offer->get('weight')->value,
      'range' => $this->rangeText($offer),
      'relative' => $this->relativeText($offer, $status, $today),
      'image' => $image ? $this->fileUrlGenerator->generateString($image->getFileUri()) : NULL,
      'where' => $where,
      'review' => $offer->get('review_note')->value,
      'edit_url' => $offer->toUrl('edit-form')->toString(),
      'toggle_url' => $offer->access('update') ? $toggle->getGeneratedUrl() : NULL,
      'toggle_label' => $offer->isPublished() ? $this->t('Turn off') : $this->t('Turn on'),
    ];
  }

  /**
   * Describes an offer's dates as a short range.
   */
  protected function rangeText(OfferInterface $offer): string {
    $start = $offer->getStartDate();
    $end = $offer->getEndDate();
    if (!$start && !$end) {
      return (string) $this->t('Always on');
    }
    if (!$start) {
      return (string) $this->t('Until @end', ['@end' => $this->shortDate($end)]);
    }
    if (!$end) {
      return (string) $this->t('From @start', ['@start' => $this->shortDate($start)]);
    }
    return (string) $this->t('@start to @end', ['@start' => $this->shortDate($start), '@end' => $this->shortDate($end)]);
  }

  /**
   * Describes where an offer is in time, relative to today.
   */
  protected function relativeText(OfferInterface $offer, string $status, string $today): string {
    $days = fn(string $from, string $to) => (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    $end = $offer->getEndDate();
    $start = $offer->getStartDate();
    return (string) match ($status) {
      'live' => $end === NULL
        ? $this->t('No end date')
        : ($end === $today ? $this->t('Last day today') : $this->formatPlural($days($today, $end) + 1, '1 day left', '@count days left')),
      'scheduled' => $this->formatPlural($days($today, $start), 'Starts tomorrow', 'Starts in @count days'),
      'expired' => $this->formatPlural($days($end, $today), 'Ended yesterday', 'Ended @count days ago'),
      default => $this->t('Hidden until turned on'),
    };
  }

  /**
   * Returns a bar for the season strip, or NULL when outside the window.
   */
  protected function stripBar(OfferInterface $offer, string $status, string $today): ?array {
    if ($status === 'unpublished') {
      return NULL;
    }
    $window_start = $this->shift($today, -self::STRIP_BEFORE);
    $window_end = $this->shift($today, self::STRIP_AFTER);
    $start = $offer->getStartDate();
    $end = $offer->getEndDate();
    if (($end !== NULL && $end < $window_start) || ($start !== NULL && $start > $window_end)) {
      return NULL;
    }
    $left = $start === NULL || $start < $window_start ? 0 : $this->stripPosition($start, $today);
    // The end date is inclusive, so the bar runs to the end of that day.
    $right = $end === NULL || $end >= $window_end ? 100 : $this->stripPosition($this->shift($end, 1), $today);
    return [
      'status' => $status,
      'left' => round($left, 3),
      'width' => round(max(1.2, $right - $left), 3),
      'open_start' => $start === NULL || $start < $window_start,
      'open_end' => $end === NULL || $end >= $window_end,
    ];
  }

  /**
   * Returns a date's position on the season strip, as a percentage.
   */
  protected function stripPosition(string $date, string $today): float {
    $window_start = new \DateTimeImmutable($this->shift($today, -self::STRIP_BEFORE));
    $offset = (int) $window_start->diff(new \DateTimeImmutable($date))->format('%r%a');
    return 100 * $offset / (self::STRIP_BEFORE + self::STRIP_AFTER);
  }

  /**
   * Returns month labels for the season strip.
   */
  protected function stripMonths(string $today): array {
    $months = [];
    $cursor = new \DateTimeImmutable($this->shift($today, -self::STRIP_BEFORE));
    $end = new \DateTimeImmutable($this->shift($today, self::STRIP_AFTER));
    $cursor = $cursor->modify('first day of next month');
    while ($cursor <= $end) {
      $months[] = [
        'label' => $cursor->format('M'),
        'left' => round($this->stripPosition($cursor->format('Y-m-d'), $today), 3),
      ];
      $cursor = $cursor->modify('first day of next month');
    }
    return $months;
  }

  /**
   * Writes the sentence at the top of the manager.
   */
  protected function summary(array $groups, string $today): string {
    $live = count($groups['live']['offers']);
    $soon = count(array_filter($groups['scheduled']['offers'], fn($row) => $row['start'] <= $this->shift($today, 14)));
    $ending = count(array_filter($groups['live']['offers'], fn($row) => $row['end'] !== NULL && $row['end'] <= $this->shift($today, 7)));
    if (!$live && !$groups['scheduled']['offers'] && !$groups['expired']['offers'] && !$groups['unpublished']['offers']) {
      return (string) $this->t('No offers yet. Add one and choose the dates it should run, and it goes up and comes down on its own.');
    }
    $parts = [$this->formatPlural($live, 'One offer is showing on your website.', '@count offers are showing on your website.')];
    if (!$live) {
      $parts = [$this->t('Nothing is showing on your website right now.')];
    }
    if ($ending) {
      $parts[] = $this->formatPlural($ending, 'One ends this week.', '@count end this week.');
    }
    if ($soon) {
      $parts[] = $this->formatPlural($soon, 'One more starts in the next two weeks.', '@count more start in the next two weeks.');
    }
    return implode(' ', array_map('strval', $parts));
  }

  /**
   * Tells site administrators about pages still waiting to be migrated.
   */
  protected function setupNotice(): ?array {
    if (!$this->currentUser->hasPermission('administer mna offers')) {
      return NULL;
    }
    $count = count($this->adapter->findImportablePages());
    if (!$count) {
      return NULL;
    }
    return [
      'text' => $this->formatPlural($count, '1 page still has offers typed into it.', '@count pages still have offers typed into them.'),
      'url' => Url::fromRoute('mna_offers.import')->toString(),
      'link' => $this->t('Review the migration'),
    ];
  }

  /**
   * Formats a Y-m-d date briefly, without shifting it across timezones.
   */
  protected function shortDate(string $date): string {
    $format = substr($date, 0, 4) === substr($this->clock->today(), 0, 4) ? 'M j' : 'M j, Y';
    return $this->dateFormatter->format(strtotime($date . ' 12:00:00 UTC'), 'custom', $format, 'UTC');
  }

  /**
   * Adds days to a Y-m-d date.
   */
  protected function shift(string $date, int $days): string {
    return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
  }

}
