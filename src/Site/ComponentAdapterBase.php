<?php

namespace Drupal\mna_offers\Site;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\ContextRepositoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\ExpirationText;
use Drupal\mna_offers\OfferClock;

/**
 * Behaviour shared by both site generations.
 */
abstract class ComponentAdapterBase implements ComponentAdapterInterface {

  use StringTranslationTrait;

  /**
   * Constructs the adapter.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected OfferClock $clock,
    protected ExpirationText $expirationText,
    protected CacheBackendInterface $cache,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected DateFormatterInterface $dateFormatter,
    protected AccountProxyInterface $currentUser,
    protected ContextRepositoryInterface $contextRepository,
    protected Connection $database,
    protected ?object $exoComponentManager = NULL,
    protected ?object $exoComponentPropertyManager = NULL,
  ) {}

  /**
   * Whether a field on the component is one editors fill in.
   */
  abstract protected function isContentField(string $field_name): bool;

  /**
   * Fields on the component the offer form manages itself.
   *
   * @return string[]
   *   Field names to leave out of the component subform.
   */
  protected function managedFields(): array {
    return [];
  }

  /**
   * Returns the form display used for the component subform.
   */
  protected function componentFormDisplay(ContentEntityInterface $component): EntityFormDisplay {
    $display = EntityFormDisplay::collectRenderDisplay($component, 'default');
    foreach (array_keys($display->getComponents()) as $name) {
      if (!$this->isContentField($name) || in_array($name, $this->managedFields(), TRUE)) {
        $display->removeComponent($name);
      }
    }
    return $display;
  }

  /**
   * {@inheritdoc}
   */
  public function buildComponentForm(ContentEntityInterface $component, array $element, FormStateInterface $form_state): array {
    // The site's own form display, so each dealer's differences (two links on
    // one site, no expiration field on another, a rich-text format here and a
    // plain one there) appear exactly as they do in the page editor.
    $this->componentFormDisplay($component)->buildForm($component, $element, $form_state);
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function validateComponentForm(ContentEntityInterface $component, array &$element, FormStateInterface $form_state): void {
    $display = $this->componentFormDisplay($component);
    $display->extractFormValues($component, $element, $form_state);
    $display->validateFormValues($component, $element, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function duplicateComponent(ContentEntityInterface $component): ContentEntityInterface {
    $copy = $component->createDuplicate();
    // File (Field) Paths leaves a file alone when the entity's original already
    // held it. The source component is that original: same offer, same files.
    if (method_exists($copy, 'setOriginal')) {
      $copy->setOriginal($component);
    }
    else {
      $copy->original = $component;
    }
    return $copy;
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(ContentEntityInterface $component): string {
    $values = [];
    foreach ($component->getFields(FALSE) as $name => $items) {
      if ($this->isContentField($name) && !$items->isEmpty()) {
        $values[$name] = $items->getValue();
      }
    }
    ksort($values);
    return hash('sha256', $component->bundle() . serialize($values));
  }

  /**
   * {@inheritdoc}
   */
  public function componentImage(ContentEntityInterface $component) {
    // The first image-ish reference on the component: a file on a coupon, a
    // media item on an eXo offer.
    foreach ($component->getFields(FALSE) as $name => $items) {
      if (!$this->isContentField($name) || $items->isEmpty()) {
        continue;
      }
      $type = $items->getFieldDefinition()->getType();
      $target = $items->getFieldDefinition()->getSetting('target_type');
      if ($type === 'image') {
        return $items->entity;
      }
      if ($type === 'entity_reference' && $target === 'media' && ($media = $items->entity)) {
        $source = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
        if ($source && $media->hasField($source) && !$media->get($source)->isEmpty()) {
          return $media->get($source)->entity;
        }
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function applyEndDate(OfferInterface $offer, ?string $previous_end_date): void {
  }

  /**
   * {@inheritdoc}
   */
  public function expirationText(ContentEntityInterface $component): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function descriptionText(ContentEntityInterface $component): ?string {
    // The first long-text field is the body on both component types.
    foreach ($component->getFields(FALSE) as $name => $items) {
      $type = $items->getFieldDefinition()->getType();
      if ($this->isContentField($name) && !$items->isEmpty() && in_array($type, ['text_long', 'text_with_summary'], TRUE)) {
        return (string) $items->value;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function hasExpirationLine(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function notes(): array {
    $notes = [];

    $zone = $this->clock->getTimezone()->getName();
    if (in_array($zone, ['UTC', 'GMT', 'Etc/UTC'], TRUE)) {
      $switch = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('UTC')))
        ->setTimezone(new \DateTimeZone('America/Chicago'))
        ->format('ga');
      $notes[] = [
        'type' => 'warning',
        'message' => $this->t("This site's clock is set to UTC, so offers switch on and off at @time Minnesota time, not at midnight. Set the default time zone to America/Chicago at <a href=\":url\">Regional settings</a> so an offer ending on the 30th stays up all day on the 30th.", [
          '@time' => $switch,
          ':url' => '/admin/config/regional/settings',
        ]),
      ];
    }
    else {
      $notes[] = [
        'type' => 'status',
        'message' => $this->t('Offers switch on and off at midnight, @zone time.', ['@zone' => $zone]),
      ];
    }

    $last_cron = (int) $this->state->get('system.cron_last', 0);
    if ($last_cron && $this->time->getRequestTime() - $last_cron > 26 * 3600) {
      $notes[] = [
        'type' => 'warning',
        'message' => $this->t('Cron last ran @ago ago. Pages are cached, and an offer that ends only disappears from cached pages when cron runs.', [
          '@ago' => $this->dateFormatter->formatDiff($last_cron, $this->time->getRequestTime(), ['granularity' => 1]),
        ]),
      ];
    }

    return $notes;
  }

  /**
   * Returns the default prefix for a generated expiry line.
   */
  protected function defaultExpirationPrefix(): string {
    return 'Expires';
  }

  /**
   * Labels placements, numbering pages that have more than one.
   *
   * @param array $found
   *   Placement key => ['node' => NodeInterface].
   *
   * @return array
   *   Placement key => ['label', 'node', 'url'].
   */
  protected function labelPlacements(array $found): array {
    $per_node = [];
    foreach ($found as $key => $info) {
      $per_node[$info['node']->id()][] = $key;
    }
    $placements = [];
    foreach ($found as $key => $info) {
      $node = $info['node'];
      $keys = $per_node[$node->id()];
      $label = $node->label();
      if (count($keys) > 1) {
        $label = $this->t('@page (spot @n of @count)', [
          '@page' => $node->label(),
          '@n' => array_search($key, $keys, TRUE) + 1,
          '@count' => count($keys),
        ]);
      }
      if (!$node->isPublished()) {
        $label = $this->t('@label (unpublished page)', ['@label' => $label]);
      }
      $placements[$key] = [
        // Plain text: t() has already escaped the page title once, and every
        // screen escapes the label again when it prints it.
        'label' => html_entity_decode((string) $label, ENT_QUOTES | ENT_HTML5),
        'node' => (int) $node->id(),
        'url' => $node->toUrl()->toString(),
      ];
    }
    return $placements;
  }

}
