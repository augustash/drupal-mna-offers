<?php

namespace Drupal\mna_offers\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mna_offers\OfferClock;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Shows an "Offers" block in the Layout Builder editor.
 *
 * eXo's editor drops every block in a region that is not an eXo component, so
 * without this an Offers spot vanished from the editor and editors read it as
 * the offer having been deleted. In the editor only, the block is rendered
 * through a theme suggestion of 'block' rather than 'block' itself, which eXo
 * leaves in place, with the offers running today and a note saying where they
 * are managed. Pages that visitors see are not affected.
 *
 * @see \Drupal\exo_alchemist\Element\ExoLayoutBuilder::buildAdministrativeRegion()
 */
class OfferSlotEditorSubscriber implements EventSubscriberInterface {

  use StringTranslationTrait;

  /**
   * The block plugin of an Offers spot.
   */
  const SLOT_PLUGIN = 'mna_offers_slot';

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PlacementRenderer $renderer,
    protected OfferClock $clock,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // The event name as a string, not LayoutBuilderEvents::…: Paragraphs sites
    // have no Layout Builder. Runs after core's BlockComponentRenderArray (100)
    // and eXo's subscribers (102, 98), so the block build is complete.
    return ['section_component.build.render_array' => ['onBuildRender', 50]];
  }

  /**
   * Makes an Offers spot visible and explained in the editor.
   *
   * @param \Drupal\layout_builder\Event\SectionComponentBuildRenderArrayEvent $event
   *   The event.
   */
  public function onBuildRender($event): void {
    if (!$event->inPreview() || $event->getPlugin()->getPluginId() !== self::SLOT_PLUGIN) {
      return;
    }
    $build = $event->getBuild();
    // Empty when the block was denied; nothing to show then.
    if (!$build) {
      return;
    }

    // The node being edited comes from the editor's contexts, not the route:
    // the editor's AJAX routes (move, configure) have no node parameter.
    $host = NULL;
    $contexts = $event->getContexts();
    if (isset($contexts['layout_builder.entity']) && $contexts['layout_builder.entity']->hasContextValue()) {
      $host = $contexts['layout_builder.entity']->getContextValue();
    }
    $placement = 'lb:' . ($event->getPlugin()->getConfiguration()['slot_id'] ?? '');
    $offers = $this->renderer->build($placement, $host instanceof NodeInterface ? $host : NULL, $event->getComponent()->getRegion());

    $build['#theme'] = 'block__mna_offers_slot__editor';
    $build['#attached']['library'][] = 'mna_offers/editor';
    $build['content'] = [
      'notice' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['mna-offers-slot-editor__notice']],
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'strong',
          '#value' => $this->t('Offers'),
        ],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => $this->summary($placement, count(Element::children($offers))),
        ],
      ],
      'offers' => $offers,
    ];
    $event->setBuild($build);
  }

  /**
   * Says what the spot shows today and where its offers are managed.
   */
  protected function summary(string $placement, int $running): string {
    $where = $this->t('Add and change them under Manage Offers in the toolbar, not here.');
    if ($running) {
      return $this->formatPlural($running, 'Showing 1 offer today from Content › Offers.', 'Showing @count offers today from Content › Offers.') . ' ' . $where;
    }
    $scheduled = (int) $this->entityTypeManager->getStorage('mna_offer')->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('slots', $placement)
      ->condition('start_date', $this->clock->today(), '>')
      ->count()
      ->execute();
    $now = $scheduled
      ? $this->formatPlural($scheduled, 'No offer is showing here today; 1 is scheduled to start later.', 'No offer is showing here today; @count are scheduled to start later.')
      : $this->t('No offer is showing here today, and visitors see nothing in this spot.');
    return $now . ' ' . $where;
  }

}
