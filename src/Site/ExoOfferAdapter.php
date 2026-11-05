<?php

namespace Drupal\mna_offers\Site;

use Drupal\Component\Uuid\Php as UuidGenerator;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Core\Render\Element;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;

/**
 * Offers on the eXo / Layout Builder dealer sites.
 *
 * An offer's content is a non-reusable `mna_theme_offer` block, the same
 * entity Layout Builder stores for an inline Offer component, and it renders
 * through Layout Builder's own component pipeline so eXo applies the same
 * wrapper, modifiers and first/last markers it always has. Offers appear on a
 * page wherever an "Offers" block (mna_offers_slot) sits in a section; that
 * block is expanded into the offers themselves before eXo sees the region.
 */
class ExoOfferAdapter extends ComponentAdapterBase {

  const DEFINITION = 'mna_theme_offer';

  const SLOT_PLUGIN = 'mna_offers_slot';

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'exo';
  }

  /**
   * {@inheritdoc}
   */
  public function isSupported(): bool {
    return $this->moduleHandler->moduleExists('exo_alchemist')
      && $this->moduleHandler->moduleExists('layout_builder')
      && $this->definition() !== NULL;
  }

  /**
   * Returns the eXo Offer component definition.
   *
   * @return \Drupal\exo_alchemist\Definition\ExoComponentDefinition|null
   *   The definition, or NULL when the component is not installed.
   */
  protected function definition() {
    return $this->exoComponentManager?->getInstalledDefinition(self::DEFINITION, FALSE);
  }

  /**
   * Returns the block_content bundle backing the Offer component.
   */
  protected function bundle(): string {
    return $this->definition()?->safeId() ?? '';
  }

  /**
   * Maps an eXo field name such as 'title' to its storage field name.
   */
  protected function fieldName(string $name): ?string {
    $definition = $this->definition();
    if ($definition && $definition->hasField($name)) {
      return $definition->getField($name)->getFieldName();
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function componentName(): string {
    return (string) $this->t('offer component');
  }

  /**
   * {@inheritdoc}
   */
  public function componentLabel(ContentEntityInterface $component): string {
    foreach (['title', 'supertitle', 'subtitle'] as $name) {
      $field = $this->fieldName($name);
      if ($field && $component->hasField($field) && !$component->get($field)->isEmpty()) {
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
    $definition = $this->definition();
    // eXo's own instance of the component, so a new offer starts with the
    // modifiers (background, colours) an editor would get in Layout Builder.
    $block = $this->exoComponentManager->cloneEntity($definition);
    if (!$block) {
      $block = $this->entityTypeManager->getStorage('block_content')->create([
        'type' => $this->bundle(),
        'info' => 'Instance of ' . $definition->getLabel(),
        'alchemist_default' => FALSE,
      ]);
    }
    $block->setNonReusable();
    // The example wording eXo seeds a preview with is not an offer.
    foreach ($block->getFields(FALSE) as $name => $items) {
      if ($this->isContentField($name)) {
        $items->setValue([]);
      }
    }
    return $block;
  }

  /**
   * {@inheritdoc}
   */
  protected function isContentField(string $field_name): bool {
    return str_starts_with($field_name, 'exo_field_');
  }

  /**
   * {@inheritdoc}
   */
  public function buildComponentForm(ContentEntityInterface $component, array $element, FormStateInterface $form_state): array {
    $element = parent::buildComponentForm($component, $element, $form_state);
    $definition = $this->definition();
    if (!$this->exoComponentPropertyManager || !$definition) {
      return $element;
    }
    // The Appearance choices (background colour and the like) an editor gets
    // for this component in Layout Builder, built by eXo itself.
    $this->exoComponentPropertyManager->buildForm($element, $form_state, $definition, $component);
    if (!isset($element['modifiers'])) {
      return $element;
    }
    $element['modifiers']['#type'] = 'details';
    $element['modifiers']['#title'] = $this->t('Appearance');
    $element['modifiers']['#open'] = TRUE;
    $element['modifiers']['#weight'] = 100;
    // A lone group's name, such as "Global", means nothing to an editor.
    $groups = Element::children($element['modifiers']);
    if (count($groups) === 1 && ($element['modifiers'][$groups[0]]['#type'] ?? '') === 'fieldset') {
      $element['modifiers'][$groups[0]]['#type'] = 'container';
    }
    // eXo addresses grouped settings from the form root; here they live
    // inside the offer form's component subform.
    $element['modifiers']['#parents'] = array_merge($element['#parents'], ['modifiers']);
    $this->prefixParents($element['modifiers'], $element['#parents']);
    return $element;
  }

  /**
   * Prefixes every explicit '#parents' that starts at 'modifiers'.
   */
  protected function prefixParents(array &$element, array $prefix): void {
    foreach (Element::children($element) as $key) {
      if (isset($element[$key]['#parents'][0]) && $element[$key]['#parents'][0] === 'modifiers') {
        $element[$key]['#parents'] = array_merge($prefix, $element[$key]['#parents']);
      }
      if (is_array($element[$key])) {
        $this->prefixParents($element[$key], $prefix);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateComponentForm(ContentEntityInterface $component, array &$element, FormStateInterface $form_state): void {
    parent::validateComponentForm($component, $element, $form_state);
    $submitted = $form_state->getValue(array_merge($element['#parents'], ['modifiers']));
    if (!is_array($submitted) || !$component->hasField('exo_modifiers')) {
      return;
    }
    // Over what is stored rather than in place of it, so settings eXo does
    // not offer for editing keep their values.
    $stored = $component->get('exo_modifiers')->isEmpty() ? [] : $component->get('exo_modifiers')->first()->value;
    // A fresh item rather than the one eXo read while building the form: a
    // map item that has been read keeps that copy, and saving writes the
    // copy instead of the new value, which empties the field.
    $component->set('exo_modifiers', NULL);
    $component->set('exo_modifiers', ['value' => array_replace_recursive($stored ?: [], $submitted)]);
  }

  /**
   * {@inheritdoc}
   */
  public function duplicateComponent(ContentEntityInterface $component): ContentEntityInterface {
    // Offer images are media references, which File (Field) Paths never moves,
    // and eXo's own presave work should see a plain new block.
    $copy = $component->createDuplicate();
    $copy->setNonReusable();
    return $copy;
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(ContentEntityInterface $component): string {
    $modifiers = $component->hasField('exo_modifiers') ? $component->get('exo_modifiers')->getValue() : [];
    return hash('sha256', parent::fingerprint($component) . serialize($modifiers));
  }

  /**
   * {@inheritdoc}
   */
  public function saveComponent(ContentEntityInterface $component, OfferInterface $offer): void {
    /** @var \Drupal\block_content\BlockContentInterface $component */
    $component->setNonReusable();
    $component->setNewRevision(TRUE);
    $component->save();
    $offer->set('component', $component);
  }

  /**
   * {@inheritdoc}
   */
  public function renderOffer(OfferInterface $offer, ?NodeInterface $host = NULL, string $region = 'content'): array {
    $block = $offer->getComponent();
    if (!$block) {
      return [];
    }
    // The same configuration Layout Builder stores for an inline Offer, so the
    // component goes through BlockComponentRenderArray and eXo's handlers
    // exactly as one placed by an editor would.
    $component = new SectionComponent($block->uuid(), $region, [
      'id' => 'inline_block:' . $block->bundle(),
      'label' => '',
      'label_display' => FALSE,
      'provider' => 'layout_builder',
      'view_mode' => 'full',
      'block_id' => $block->id(),
      'block_revision_id' => $block->getRevisionId(),
      'block_serialized' => NULL,
    ]);
    // The contexts LayoutBuilderEntityViewDisplay passes for a page view. eXo
    // reads a missing 'entity' context as "inside the Layout Builder editor"
    // and adds editing markup, so it must always be present.
    $entity = $host ?? $offer;
    $contexts = $this->contextRepository->getRuntimeContexts(array_keys($this->contextRepository->getAvailableContexts()));
    $contexts['view_mode'] = new Context(ContextDefinition::create('string'), 'full');
    $contexts['entity'] = EntityContext::fromEntity($entity);
    $contexts['layout_builder.entity'] = EntityContext::fromEntity($entity);
    return $component->toRenderArray($contexts);
  }

  /**
   * Replaces "Offers" blocks in a node's layout build with the offers.
   *
   * Runs from hook_node_view(), before eXo's hook_entity_view() marks the first
   * and last component of each region, so an offer at the end of a region gets
   * the same exo-component-last treatment a hand-placed one would.
   */
  public function expandPlacements(array &$build, NodeInterface $node, PlacementRenderer $renderer): void {
    if (empty($build['_layout_builder'])) {
      return;
    }
    foreach (Element::children($build['_layout_builder']) as $delta) {
      foreach (Element::children($build['_layout_builder'][$delta]) as $region) {
        $children = Element::children($build['_layout_builder'][$delta][$region]);
        $has_slot = FALSE;
        foreach ($children as $key) {
          if (($build['_layout_builder'][$delta][$region][$key]['#plugin_id'] ?? '') === self::SLOT_PLUGIN) {
            $has_slot = TRUE;
          }
        }
        if (!$has_slot) {
          continue;
        }
        // Rebuild the region in order, splicing each slot's offers into its
        // position so array order and #weight agree.
        $region_build = $build['_layout_builder'][$delta][$region];
        $rebuilt = [];
        foreach ($region_build as $key => $value) {
          if (!is_array($value) || !in_array($key, $children, TRUE) || ($value['#plugin_id'] ?? '') !== self::SLOT_PLUGIN) {
            $rebuilt[$key] = $value;
            continue;
          }
          $placement = 'lb:' . ($value['#configuration']['slot_id'] ?? '');
          $weight = $value['#weight'] ?? 0;
          $items = $renderer->build($placement, $node, $region);
          foreach (Element::children($items) as $offer_key) {
            $item = $items[$offer_key];
            $item['#weight'] = $weight;
            // Keyed by spot too: one offer can be in two spots of a region.
            $rebuilt[$key . '__' . $offer_key] = $item;
          }
          CacheableMetadata::createFromRenderArray($build)
            ->merge(CacheableMetadata::createFromRenderArray($items))
            ->applyTo($build);
        }
        $build['_layout_builder'][$delta][$region] = $rebuilt;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function placements(): array {
    $cid = 'mna_offers:placements:exo';
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $found = [];
    foreach ($this->layoutNodes() as $node) {
      foreach ($this->sections($node) as $section) {
        foreach ($this->componentsInOrder($section) as $component) {
          if ($component->getPluginId() === self::SLOT_PLUGIN) {
            $found['lb:' . ($component->get('configuration')['slot_id'] ?? '')] = ['node' => $node];
          }
        }
      }
    }
    $placements = $this->labelPlacements($found);
    $this->cache->set($cid, $placements, CacheBackendInterface::CACHE_PERMANENT, ['node_list', 'mna_offer_list']);
    return $placements;
  }

  /**
   * {@inheritdoc}
   */
  public function findImportablePages(): array {
    $bundle = $this->bundle();
    $pages = [];
    foreach ($this->layoutNodes($bundle) as $node) {
      $runs = [];
      foreach ($this->sections($node) as $section) {
        foreach ($this->runs($section, $bundle) as $run) {
          $runs[] = array_column($run, 'block');
        }
      }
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
    $bundle = $this->bundle();
    $keys = [];
    $sections = $this->sections($node);
    foreach ($sections as $section) {
      foreach ($this->runs($section, $bundle) as $run) {
        $slot_id = (new UuidGenerator())->generate();
        $key = 'lb:' . $slot_id;
        $make_offers(array_column($run, 'block'), $key);
        $first = $run[0]['component'];
        $slot = new SectionComponent($slot_id, $first->getRegion(), [
          'id' => self::SLOT_PLUGIN,
          'label' => 'Offers',
          'label_display' => '0',
          'provider' => 'mna_offers',
          'slot_id' => $slot_id,
        ]);
        foreach ($run as $item) {
          $section->removeComponent($item['component']->getUuid());
        }
        $section->appendComponent($slot);
        $slot->setWeight($first->getWeight());
        $keys[] = $key;
      }
    }
    if ($keys) {
      $this->saveLayout($node, $sections, (string) $this->t('Offers moved to Content › Offers.'));
    }
    return $keys;
  }

  /**
   * {@inheritdoc}
   */
  public function returnPlacementsToPage(NodeInterface $node, array $offers_by_placement): array {
    $returned = [];
    $today = $this->clock->today();
    $sections = $this->sections($node);
    foreach ($sections as $section) {
      foreach ($this->componentsInOrder($section) as $component) {
        $key = 'lb:' . ($component->get('configuration')['slot_id'] ?? '');
        if ($component->getPluginId() !== self::SLOT_PLUGIN || !isset($offers_by_placement[$key])) {
          continue;
        }
        $blocks = [];
        foreach ($offers_by_placement[$key] as $offer) {
          /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
          $copy = $this->duplicateComponent($offer->getComponent());
          if ($offer->getStatusLabel($today) !== 'live') {
            $copy->setUnpublished();
          }
          // Serialized, so Layout Builder saves the block and records its
          // usage exactly as it does for a block added in the editor.
          $blocks[] = ['id' => 'inline_block:' . $copy->bundle(), 'block_serialized' => serialize($copy)];
        }
        $this->fillSpot($section, $component, $blocks);
        $returned[] = $key;
      }
    }
    if ($returned) {
      $this->saveLayout($node, $sections, (string) $this->t('Offers returned to the page from Content › Offers.'));
    }
    return $returned;
  }

  /**
   * {@inheritdoc}
   *
   * The node gets copies of its sections with each Offers block replaced by
   * the running offers as inline blocks, which is what code that reads a
   * layout, such as eXo's smart image token, expects to find.
   */
  public function withOffersInPlace(NodeInterface $node, PlacementRenderer $renderer, callable $callback): mixed {
    if (!$node->hasField('layout_builder__layout')) {
      return NULL;
    }
    $stored = $node->get('layout_builder__layout')->getValue();
    $sections = [];
    $filled = FALSE;
    foreach ($this->sections($node) as $section) {
      $copy = Section::fromArray($section->toArray());
      foreach ($this->componentsInOrder($copy) as $component) {
        if ($component->getPluginId() !== self::SLOT_PLUGIN) {
          continue;
        }
        $blocks = [];
        foreach ($renderer->activeOffers('lb:' . ($component->get('configuration')['slot_id'] ?? '')) as $offer) {
          if ($block = $offer->getComponent()) {
            $blocks[] = [
              'id' => 'inline_block:' . $block->bundle(),
              'block_id' => $block->id(),
              'block_revision_id' => $block->getRevisionId(),
            ];
          }
        }
        $this->fillSpot($copy, $component, $blocks);
        $filled = TRUE;
      }
      $sections[] = $copy;
    }
    if (!$filled) {
      return NULL;
    }
    $node->set('layout_builder__layout', $sections);
    try {
      return $callback($node);
    }
    finally {
      $node->set('layout_builder__layout', $stored);
    }
  }

  /**
   * Replaces an Offers block in a section with inline blocks, in its place.
   *
   * @param \Drupal\layout_builder\Section $section
   *   The section holding the spot.
   * @param \Drupal\layout_builder\SectionComponent $spot
   *   The Offers block.
   * @param array $blocks
   *   One inline block configuration per offer, in display order, each with
   *   'id' and either 'block_serialized' or 'block_id' and 'block_revision_id'.
   */
  protected function fillSpot(Section $section, SectionComponent $spot, array $blocks): void {
    $weight = $spot->getWeight();
    $region = $spot->getRegion();
    // The spot may hold more offers than it replaced, so the components after
    // it move down to keep every offer ahead of them.
    if (count($blocks) > 1) {
      foreach ($section->getComponents() as $later) {
        if ($later->getRegion() === $region && $later->getWeight() > $weight) {
          $later->setWeight($later->getWeight() + count($blocks) - 1);
        }
      }
    }
    $section->removeComponent($spot->getUuid());
    foreach (array_values($blocks) as $i => $configuration) {
      $inline = new SectionComponent((new UuidGenerator())->generate(), $region, $configuration + [
        'label' => '',
        'label_display' => FALSE,
        'provider' => 'layout_builder',
        'view_mode' => 'full',
      ]);
      $section->appendComponent($inline);
      $inline->setWeight($weight + $i);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function install(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function notes(): array {
    $notes = parent::notes();
    $notes[] = [
      'type' => 'status',
      'message' => $this->t("Offer components on this site have no expiry line, so visitors never see an offer's end date. The end date still takes the offer down on time."),
    ];
    $notes[] = [
      'type' => 'status',
      'message' => $this->t('In Layout Builder a page shows an "Offers" spot where its offers used to be. Edit the offers themselves here, not in Layout Builder.'),
    ];
    return $notes;
  }

  /**
   * Loads nodes that have a Layout Builder override.
   *
   * @param string|null $bundle
   *   When given, only nodes that use an inline block of this bundle.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Nodes, in id order.
   */
  protected function layoutNodes(?string $bundle = NULL): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $fields = $this->entityFieldManager->getFieldStorageDefinitions('node');
    if (!isset($fields['layout_builder__layout'])) {
      return [];
    }
    if ($bundle !== NULL) {
      $query = $this->database->select('inline_block_usage', 'u')->fields('u', ['layout_entity_id']);
      $query->join('block_content_field_data', 'b', 'b.id = u.block_content_id');
      $query->condition('u.layout_entity_type', 'node')->condition('b.type', $bundle)->distinct();
      $nids = $query->execute()->fetchCol();
    }
    else {
      $nids = $storage->getQuery()->accessCheck(FALSE)->exists('layout_builder__layout')->execute();
    }
    sort($nids);
    return $nids ? $storage->loadMultiple($nids) : [];
  }

  /**
   * Returns a node's override sections.
   *
   * @return \Drupal\layout_builder\Section[]
   *   The sections.
   */
  protected function sections(NodeInterface $node): array {
    if (!$node->hasField('layout_builder__layout')) {
      return [];
    }
    return $node->get('layout_builder__layout')->getSections();
  }

  /**
   * Returns a section's components region by region, in weight order.
   *
   * @return \Drupal\layout_builder\SectionComponent[]
   *   The components.
   */
  protected function componentsInOrder(Section $section): array {
    $by_region = [];
    foreach ($section->getComponents() as $component) {
      $by_region[$component->getRegion()][] = $component;
    }
    $ordered = [];
    foreach ($by_region as $components) {
      usort($components, fn($a, $b) => $a->getWeight() <=> $b->getWeight());
      array_push($ordered, ...$components);
    }
    return $ordered;
  }

  /**
   * Groups adjacent Offer components in a section into runs.
   *
   * @return array
   *   Runs, each a list of ['component' => SectionComponent, 'block' => block].
   */
  protected function runs(Section $section, string $bundle): array {
    $storage = $this->entityTypeManager->getStorage('block_content');
    $runs = [];
    $run = [];
    $region = NULL;
    foreach ($this->componentsInOrder($section) as $component) {
      if ($component->getRegion() !== $region) {
        if ($run) {
          $runs[] = $run;
        }
        $run = [];
        $region = $component->getRegion();
      }
      $configuration = $component->get('configuration');
      $block = NULL;
      if (($configuration['id'] ?? '') === 'inline_block:' . $bundle && !empty($configuration['block_revision_id'])) {
        $block = $storage->loadRevision($configuration['block_revision_id']);
      }
      if ($block) {
        $run[] = ['component' => $component, 'block' => $block];
        continue;
      }
      if ($run) {
        $runs[] = $run;
      }
      $run = [];
    }
    if ($run) {
      $runs[] = $run;
    }
    return $runs;
  }

  /**
   * Saves a node with changed sections as a new revision.
   */
  protected function saveLayout(NodeInterface $node, array $sections, string $message): void {
    $node->set('layout_builder__layout', $sections);
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($message);
    $node->setRevisionUserId($this->currentUser->id());
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->save();
  }

}
