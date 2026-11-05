<?php

namespace Drupal\mna_offers\Site;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;

/**
 * Stands in on a site with neither coupons nor eXo Offer components.
 *
 * The module refuses to install on such a site, so this only exists to keep
 * the container from failing while the requirement check explains why.
 */
class UnsupportedAdapter extends ComponentAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'unsupported';
  }

  /**
   * {@inheritdoc}
   */
  public function isSupported(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function componentName(): string {
    return (string) $this->t('offer');
  }

  /**
   * {@inheritdoc}
   */
  public function componentLabel(ContentEntityInterface $component): string {
    return $component->label() ?? '';
  }

  /**
   * {@inheritdoc}
   */
  public function createComponent(): ContentEntityInterface {
    throw new \LogicException('This site has no offer component to create.');
  }

  /**
   * {@inheritdoc}
   */
  protected function isContentField(string $field_name): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function saveComponent(ContentEntityInterface $component, OfferInterface $offer): void {
  }

  /**
   * {@inheritdoc}
   */
  public function renderOffer(OfferInterface $offer, ?NodeInterface $host = NULL, string $region = 'content'): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function withOffersInPlace(NodeInterface $node, PlacementRenderer $renderer, callable $callback): mixed {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function placements(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function findImportablePages(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function replaceRunsWithPlacements(NodeInterface $node, callable $make_offers): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function returnPlacementsToPage(NodeInterface $node, array $offers_by_placement): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function install(): array {
    return [];
  }

}
