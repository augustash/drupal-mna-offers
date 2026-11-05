<?php

namespace Drupal\mna_offers\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EditorialContentEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;
use Drupal\user\EntityOwnerTrait;

/**
 * Defines the Offer entity.
 *
 * An offer does not store its own wording, image or button. It owns one of the
 * site's existing offer components — a `coupon` paragraph on the Paragraphs
 * sites, a `mna_theme_offer` block on the eXo sites — and adds what those
 * components never had: real start and end dates, a place in one list, and a
 * record of which pages show it. Rendering the site's own component is what
 * keeps an offer looking exactly like the coupons it replaced, including the
 * per-site template, phone number and webform modal.
 *
 * @ContentEntityType(
 *   id = "mna_offer",
 *   label = @Translation("Offer"),
 *   label_collection = @Translation("Offers"),
 *   label_singular = @Translation("offer"),
 *   label_plural = @Translation("offers"),
 *   label_count = @PluralTranslation(
 *     singular = "@count offer",
 *     plural = "@count offers",
 *   ),
 *   handlers = {
 *     "storage" = "Drupal\Core\Entity\Sql\SqlContentEntityStorage",
 *     "view_builder" = "Drupal\Core\Entity\EntityViewBuilder",
 *     "list_builder" = "Drupal\mna_offers\OfferListBuilder",
 *     "access" = "Drupal\mna_offers\OfferAccessControlHandler",
 *     "form" = {
 *       "default" = "Drupal\mna_offers\Form\OfferForm",
 *       "add" = "Drupal\mna_offers\Form\OfferForm",
 *       "edit" = "Drupal\mna_offers\Form\OfferForm",
 *       "delete" = "Drupal\Core\Entity\ContentEntityDeleteForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\AdminHtmlRouteProvider",
 *     },
 *   },
 *   base_table = "mna_offer",
 *   revision_table = "mna_offer_revision",
 *   show_revision_ui = TRUE,
 *   translatable = FALSE,
 *   admin_permission = "administer mna offers",
 *   collection_permission = "manage mna offers",
 *   entity_keys = {
 *     "id" = "id",
 *     "revision" = "vid",
 *     "label" = "title",
 *     "uuid" = "uuid",
 *     "published" = "status",
 *     "owner" = "uid",
 *   },
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_uid",
 *     "revision_created" = "revision_timestamp",
 *     "revision_log_message" = "revision_log",
 *   },
 *   links = {
 *     "collection" = "/admin/content/offers",
 *     "add-form" = "/admin/content/offers/add",
 *     "edit-form" = "/admin/content/offers/{mna_offer}/edit",
 *     "delete-form" = "/admin/content/offers/{mna_offer}/delete",
 *   },
 * )
 */
class Offer extends EditorialContentEntityBase implements OfferInterface {

  use EntityOwnerTrait;

  /**
   * Set while an import is saving offers, so the expiry line is left alone.
   *
   * @var bool
   */
  public bool $importing = FALSE;

  /**
   * {@inheritdoc}
   */
  public static function preCreate(EntityStorageInterface $storage, array &$values) {
    parent::preCreate($storage, $values);
    $values += ['uid' => \Drupal::currentUser()->id()];
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage) {
    parent::preSave($storage);
    $adapter = \Drupal::service('mna_offers.adapter');
    $component = $this->getComponent();
    if ($component && !$this->importing) {
      // Keep the printed expiry line in step with the end date, but only when
      // the date actually changed: an untouched offer keeps the dealer's words.
      $original = $this->isNew() ? NULL : (method_exists($this, 'getOriginal') ? $this->getOriginal() : ($this->original ?? NULL));
      $previous = $original instanceof OfferInterface ? $original->getEndDate() : NULL;
      if ($this->isNew() || $previous !== $this->getEndDate()) {
        $adapter->applyEndDate($this, $previous);
      }
    }
    if ($component) {
      $label = $adapter->componentLabel($component);
      $this->set('title', mb_substr($label !== '' ? $label : (string) new TranslatableMarkup('Untitled offer'), 0, 255));
    }
    elseif ($this->get('title')->isEmpty()) {
      $this->set('title', (string) new TranslatableMarkup('Untitled offer'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities) {
    parent::postDelete($storage, $entities);
    // The component exists only to be this offer's content, so it goes too.
    foreach ($entities as $offer) {
      /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
      $component = $offer->getComponent();
      if ($component && !$component->isNew()) {
        $component->delete();
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getComponent(): ?ContentEntityInterface {
    return $this->get('component')->entity;
  }

  /**
   * {@inheritdoc}
   */
  public function getStartDate(): ?string {
    return $this->get('start_date')->value ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getEndDate(): ?string {
    return $this->get('end_date')->value ?: NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlots(): array {
    return array_values(array_filter(array_column($this->get('slots')->getValue(), 'value')));
  }

  /**
   * {@inheritdoc}
   */
  public function getStatusLabel(?string $today = NULL): string {
    $today = $today ?: \Drupal::service('mna_offers.clock')->today();
    if (!$this->isPublished()) {
      return 'unpublished';
    }
    $start = $this->getStartDate();
    $end = $this->getEndDate();
    if ($start !== NULL && $start > $today) {
      return 'scheduled';
    }
    // The end date is inclusive: an offer ending today shows all day today.
    if ($end !== NULL && $end < $today) {
      return 'expired';
    }
    return 'live';
  }

  /**
   * Returns the entity type an offer's component is stored as on this site.
   *
   * Decided by the site's generation rather than configured, because the two
   * generations can never coexist on one site and the storage columns of an
   * entity_reference_revisions field do not depend on the target type.
   */
  public static function componentTargetType(): string {
    return \Drupal::moduleHandler()->moduleExists('exo_alchemist') ? 'block_content' : 'paragraph';
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);

    // Derived from the component on save; editors never type it separately.
    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Title'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setRevisionable(TRUE);

    $fields['component'] = BaseFieldDefinition::create('entity_reference_revisions')
      ->setLabel(t('Offer content'))
      ->setDescription(t("The site's own offer component that holds this offer's wording, image and button."))
      ->setSetting('target_type', static::componentTargetType())
      ->setRevisionable(TRUE)
      ->setRequired(TRUE);

    $fields['start_date'] = BaseFieldDefinition::create('datetime')
      ->setLabel(t('Start date'))
      ->setDescription(t('The first day this offer shows. Leave empty to start straight away.'))
      ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATE)
      ->setRevisionable(TRUE)
      ->setDisplayOptions('form', ['type' => 'datetime_default', 'weight' => 0])
      ->setDisplayConfigurable('form', TRUE);

    $fields['end_date'] = BaseFieldDefinition::create('datetime')
      ->setLabel(t('End date'))
      ->setDescription(t('The last day this offer shows. It is on the site all of this day and gone the next morning. Leave empty for an offer with no end date.'))
      ->setSetting('datetime_type', DateTimeItem::DATETIME_TYPE_DATE)
      ->setRevisionable(TRUE)
      ->setDisplayOptions('form', ['type' => 'datetime_default', 'weight' => 1])
      ->setDisplayConfigurable('form', TRUE);

    // Keys of the placements this offer shows in. A placement is one "Offers"
    // spot on one page, so an offer can be on the offers page without also
    // appearing everywhere else a coupon used to be.
    $fields['slots'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Shows on'))
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED)
      ->setSetting('max_length', 128)
      ->setRevisionable(TRUE);

    $fields['weight'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Weight'))
      ->setDescription(t('Lower numbers show first.'))
      ->setDefaultValue(0)
      ->setRevisionable(TRUE)
      ->setDisplayOptions('form', ['type' => 'number', 'weight' => 20])
      ->setDisplayConfigurable('form', TRUE);

    $fields['status']
      ->setLabel(t('Published'))
      ->setDescription(t('Unpublished offers never show, whatever their dates say.'))
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'settings' => ['display_label' => TRUE],
        'weight' => 21,
      ])
      ->setDisplayConfigurable('form', TRUE);

    // Unlimited: the note quotes the dealer's own wording, which can be a
    // whole sentence of the description.
    $fields['review_note'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Needs a look'))
      ->setDescription(t('Why the import could not settle this offer on its own. Cleared when the offer is saved.'))
      ->setRevisionable(TRUE);

    $fields['source'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Imported from'))
      ->setDescription(t('The component this offer was copied from, as entity_type:id.'))
      ->setSetting('max_length', 128);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Authored by'))
      ->setSetting('target_type', 'user')
      ->setDefaultValueCallback(static::class . '::getDefaultEntityOwner')
      ->setRevisionable(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'))
      ->setRevisionable(TRUE);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'))
      ->setRevisionable(TRUE);

    return $fields;
  }

}
