<?php

namespace Drupal\mna_offers\Plugin\Block;

use Drupal\Component\Uuid\Php as UuidGenerator;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * An "Offers" spot in a Layout Builder layout.
 *
 * On a node page this block never renders itself: mna_offers_node_view()
 * replaces it with the offers so they sit in the region as siblings. build()
 * only runs where that swap cannot happen, such as a preview.
 */
#[Block(
  id: 'mna_offers_slot',
  admin_label: new TranslatableMarkup('Offers'),
  category: new TranslatableMarkup('Offers'),
)]
class OfferSlotBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * The placement renderer.
   */
  protected PlacementRenderer $renderer;

  /**
   * The current route match.
   */
  protected RouteMatchInterface $routeMatch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->renderer = $container->get('mna_offers.placement_renderer');
    $instance->routeMatch = $container->get('current_route_match');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return ['slot_id' => ''] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state) {
    if (empty($this->configuration['slot_id'])) {
      $this->configuration['slot_id'] = (new UuidGenerator())->generate();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function build() {
    $node = $this->routeMatch->getParameter('node');
    return $this->renderer->build('lb:' . $this->configuration['slot_id'], $node instanceof NodeInterface ? $node : NULL);
  }

}
