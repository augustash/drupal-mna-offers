<?php

namespace Drupal\mna_offers\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Makes an offer's eXo block visible exactly when the offer is.
 *
 * A non-reusable block_content has no access of its own; core asks who it
 * belongs to. Layout Builder answers for blocks in a layout, and this answers
 * for blocks that belong to an offer.
 */
class OfferComponentAccessSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // The event name as a string, not BlockContentEvents::…: naming a class
    // from a module that may not be enabled here would break the container.
    return ['block_content.get_dependency' => ['onGetDependency', -100]];
  }

  /**
   * Sets the owning offer as the block's access dependency.
   *
   * @param \Drupal\block_content\Event\BlockContentGetDependencyEvent $event
   *   The event.
   */
  public function onGetDependency($event): void {
    if ($event->getAccessDependency() || !$this->entityTypeManager->hasDefinition('mna_offer')) {
      return;
    }
    $block = $event->getBlockContentEntity();
    $ids = $this->entityTypeManager->getStorage('mna_offer')->getQuery()
      ->accessCheck(FALSE)
      ->condition('component', $block->id())
      ->range(0, 1)
      ->execute();
    if ($ids) {
      $event->setAccessDependency($this->entityTypeManager->getStorage('mna_offer')->load(reset($ids)));
    }
  }

}
