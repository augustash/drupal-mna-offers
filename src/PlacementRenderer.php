<?php

namespace Drupal\mna_offers;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Drupal\node\NodeInterface;

/**
 * Builds what one placement shows: its running offers, in order.
 */
class PlacementRenderer {

  /**
   * Constructs the renderer.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ComponentAdapterInterface $adapter,
    protected OfferClock $clock,
  ) {}

  /**
   * Loads the offers showing in a placement today.
   *
   * @return \Drupal\mna_offers\Entity\OfferInterface[]
   *   Offers in display order.
   */
  public function activeOffers(string $placement): array {
    $today = $this->clock->today();
    $query = $this->entityTypeManager->getStorage('mna_offer')->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('slots', $placement);
    $start = $query->orConditionGroup()
      ->notExists('start_date')
      ->condition('start_date', $today, '<=');
    $end = $query->orConditionGroup()
      ->notExists('end_date')
      ->condition('end_date', $today, '>=');
    $ids = $query->condition($start)->condition($end)
      ->sort('weight')
      ->sort('id')
      ->execute();
    return $ids ? $this->entityTypeManager->getStorage('mna_offer')->loadMultiple($ids) : [];
  }

  /**
   * Builds a placement's offers.
   *
   * @param string $placement
   *   The placement key.
   * @param \Drupal\node\NodeInterface|null $host
   *   The page the placement is on.
   * @param string $region
   *   The layout region, on sites that have them.
   *
   * @return array
   *   A render array with one child per offer and no wrapper markup, because
   *   the offers must sit exactly where the old components sat in the DOM.
   */
  public function build(string $placement, ?NodeInterface $host = NULL, string $region = 'content'): array {
    $build = [];
    // Which offers run is a statement about today, so it holds until midnight
    // and until any offer changes.
    $cacheability = (new CacheableMetadata())
      ->addCacheTags(['mna_offer_list'])
      ->setCacheMaxAge($this->clock->secondsUntilMidnight());

    foreach ($this->activeOffers($placement) as $offer) {
      $cacheability->addCacheableDependency($offer);
      $item = $this->adapter->renderOffer($offer, $host, $region);
      if ($item) {
        $build['mna_offer_' . $offer->id()] = $item;
      }
    }
    $cacheability->applyTo($build);
    return $build;
  }

}
