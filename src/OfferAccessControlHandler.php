<?php

namespace Drupal\mna_offers;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Access controller for the Offer entity.
 */
class OfferAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    /** @var \Drupal\mna_offers\Entity\OfferInterface $entity */
    switch ($operation) {
      case 'view':
        // Unpublished offers stay behind the manage permission so a stale link
        // never exposes an offer the dealer has taken down.
        if (!$entity->isPublished()) {
          return AccessResult::allowedIfHasPermission($account, 'manage mna offers')
            ->addCacheableDependency($entity);
        }
        return AccessResult::allowedIfHasPermission($account, 'view published mna offers')
          ->addCacheableDependency($entity);

      case 'update':
        return AccessResult::allowedIfHasPermission($account, 'manage mna offers');

      case 'delete':
        return AccessResult::allowedIfHasPermission($account, 'delete mna offers');
    }

    return parent::checkAccess($entity, $operation, $account);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    return AccessResult::allowedIfHasPermission($account, 'manage mna offers');
  }

}
