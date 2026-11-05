<?php

namespace Drupal\mna_offers\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Drupal\mna_offers\Entity\OfferInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Quick actions and the preview for offers.
 */
class OfferController extends ControllerBase {

  /**
   * The site adapter.
   */
  protected ComponentAdapterInterface $adapter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->adapter = $container->get('mna_offers.adapter');
    return $instance;
  }

  /**
   * Turns an offer off or back on from the manager.
   */
  public function toggle(OfferInterface $mna_offer): RedirectResponse {
    $on = !$mna_offer->isPublished();
    // setPublished() takes no argument: it only ever publishes.
    $on ? $mna_offer->setPublished() : $mna_offer->setUnpublished();
    $mna_offer->setNewRevision(TRUE);
    $mna_offer->setRevisionUserId($this->currentUser()->id());
    $mna_offer->setRevisionLogMessage($on ? 'Turned on from the Offers screen.' : 'Turned off from the Offers screen.');
    $mna_offer->save();
    $this->messenger()->addStatus($on
      ? $this->t('Turned on %label. It shows between its dates.', ['%label' => $mna_offer->label()])
      : $this->t('Turned off %label. It is not showing anywhere.', ['%label' => $mna_offer->label()]));
    return $this->redirect('entity.mna_offer.collection');
  }

  /**
   * Shows one offer with the website's own theme, for the edit form's preview.
   */
  public function preview(OfferInterface $mna_offer): array {
    $build = $this->adapter->renderOffer($mna_offer);
    $build['#cache']['tags'][] = 'mna_offer:' . $mna_offer->id();
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-offers-preview']],
      'offer' => $build,
    ];
  }

}
