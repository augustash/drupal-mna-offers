<?php

namespace Drupal\mna_offers\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Provides an interface for the Offer entity.
 */
interface OfferInterface extends ContentEntityInterface, EntityChangedInterface, EntityPublishedInterface, EntityOwnerInterface, RevisionLogInterface {

  /**
   * Gets the site component holding the offer's content.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   A coupon paragraph or an eXo offer block, or NULL if none is set yet.
   */
  public function getComponent(): ?ContentEntityInterface;

  /**
   * Gets the start date.
   *
   * @return string|null
   *   The start date as Y-m-d, or NULL when the offer has no start date.
   */
  public function getStartDate(): ?string;

  /**
   * Gets the end date.
   *
   * @return string|null
   *   The end date as Y-m-d, or NULL when the offer never expires.
   */
  public function getEndDate(): ?string;

  /**
   * Gets the placements this offer shows in.
   *
   * @return string[]
   *   Placement keys.
   */
  public function getSlots(): array;

  /**
   * Returns where the offer sits in its lifecycle.
   *
   * @param string|null $today
   *   Optional Y-m-d date to evaluate against. Defaults to the site's today.
   *
   * @return string
   *   One of 'live', 'scheduled', 'expired' or 'unpublished'.
   */
  public function getStatusLabel(?string $today = NULL): string;

}
