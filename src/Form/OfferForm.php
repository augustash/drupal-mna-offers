<?php

namespace Drupal\mna_offers\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\mna_offers\OfferClock;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds and edits offers.
 *
 * The main column is the site's own coupon (or eXo Offer) form, so a dealer
 * editor sees the fields they already know from the page editor. The sidebar
 * is what offers add: whether it is showing, when, where, and whether it is
 * switched on at all.
 */
class OfferForm extends ContentEntityForm {

  /**
   * The site adapter.
   */
  protected ComponentAdapterInterface $adapter;

  /**
   * The offer clock.
   */
  protected OfferClock $clock;

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->adapter = $container->get('mna_offers.adapter');
    $instance->clock = $container->get('mna_offers.clock');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * Returns the component being edited, kept across AJAX rebuilds.
   */
  protected function component(FormStateInterface $form_state) {
    $component = $form_state->get('mna_offers_component');
    if (!$component) {
      /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
      $offer = $this->entity;
      $component = $offer->getComponent() ?? $this->adapter->createComponent();
      $form_state->set('mna_offers_component', $component);
    }
    return $component;
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);
    /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
    $offer = $this->entity;
    $form['#attributes']['class'][] = 'mna-of';
    $form['#attached']['library'][] = 'mna_offers/form';
    $form['#attached']['drupalSettings']['mnaOffers']['today'] = $this->clock->today();

    $form['layout'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__layout']],
      '#weight' => -100,
    ];
    $form['layout']['main'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__main']],
    ];
    $form['layout']['side'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__side']],
    ];

    if (!$offer->get('review_note')->isEmpty()) {
      $form['layout']['main']['review_note'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        '#weight' => -100,
        'text' => ['#plain_text' => $offer->get('review_note')->value],
      ];
    }

    // The site's own coupon (or eXo Offer) fields, exactly as in the page
    // editor. #parents is fixed so widgets store values in one place however
    // deep the container sits, and it is not 'component': ContentEntityForm
    // copies any top-level value named after a field into that field.
    $component = [
      '#type' => 'container',
      '#parents' => ['mna_offers_component'],
      '#attributes' => ['class' => ['mna-of__component']],
    ];
    $form['layout']['main']['component'] = $this->adapter->buildComponentForm($this->component($form_state), $component, $form_state);

    if (!$offer->isNew()) {
      $form['layout']['main']['preview'] = [
        '#type' => 'details',
        '#title' => $this->t('How it looks on your website'),
        '#description' => $this->t('As last saved. Save to see your changes here.'),
        '#open' => TRUE,
        '#attributes' => ['class' => ['mna-of__preview']],
        'frame' => [
          '#type' => 'html_tag',
          '#tag' => 'iframe',
          '#attributes' => [
            'src' => Url::fromRoute('mna_offers.preview', ['mna_offer' => $offer->id()])->toString(),
            'title' => $this->t('Preview of @label', ['@label' => $offer->label()]),
            'loading' => 'lazy',
          ],
        ],
      ];
    }

    $form['layout']['side']['status_card'] = $this->statusCard();

    $form['layout']['side']['when'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__panel']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('When it shows'), '#weight' => -10],
    ];
    foreach (['start_date' => 1, 'end_date' => 2] as $field => $weight) {
      if (isset($form[$field])) {
        $form[$field]['#group'] = 'when';
        $form[$field]['#weight'] = $weight;
      }
    }
    $form['layout']['side']['when']['presets'] = [
      '#type' => 'inline_template',
      '#template' => '<div class="mna-of-presets" role="group" aria-label="{{ label }}">{% for key, text in presets %}<button type="button" data-preset="{{ key }}">{{ text }}</button>{% endfor %}</div>',
      '#context' => [
        'label' => $this->t('Quick end dates'),
        'presets' => [
          'week2' => $this->t('2 weeks'),
          'month' => $this->t('End of month'),
          'next-month' => $this->t('End of next month'),
          'none' => $this->t('No end date'),
        ],
      ],
      '#weight' => 3,
    ];
    if ($this->adapter->hasExpirationLine()) {
      $form['layout']['side']['when']['printed'] = [
        '#type' => 'inline_template',
        '#template' => '<p class="mna-of-printed">{% if line %}{{ printed }} <q>{{ line }}</q>. {% endif %}{{ help }}</p>',
        '#context' => [
          'printed' => $this->t('Printed on the offer:'),
          'line' => $this->adapter->expirationText($this->component($form_state)),
          'help' => $this->t('The expiry line is written for you whenever the end date changes.'),
        ],
        '#weight' => 4,
      ];
    }

    $form['layout']['side']['where'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__panel']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Where it shows')],
      'placements' => $this->placementsElement(),
    ];
    // Submitted at the top level, where copyFormValuesToEntity() looks for it.
    $form['layout']['side']['where']['placements']['#parents'] = ['placements'];

    $form['layout']['side']['visibility'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-of__panel']],
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('On or off'), '#weight' => -10],
    ];
    foreach (['status' => 1, 'weight' => 2, 'revision_log' => 3] as $field => $weight) {
      if (isset($form[$field])) {
        $form[$field]['#group'] = 'visibility';
        $form[$field]['#weight'] = $weight;
      }
    }
    if (isset($form['weight']['widget'][0]['value'])) {
      $form['weight']['widget'][0]['value']['#title'] = $this->t('Order');
      $form['weight']['widget'][0]['value']['#description'] = $this->t('When a page shows several offers, lower numbers come first.');
    }
    if (isset($form['revision_log']['widget'][0]['value'])) {
      $form['revision_log']['widget'][0]['value']['#title'] = $this->t('Note about this change');
      $form['revision_log']['widget'][0]['value']['#rows'] = 2;
      $form['revision_log']['widget'][0]['value']['#description'] = $this->t('Optional. Helps whoever edits it next.');
    }
    if (isset($form['revision'])) {
      $form['revision']['#access'] = FALSE;
    }
    if (isset($form['revision_information'])) {
      $form['revision_information']['#access'] = FALSE;
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state) {
    $actions = parent::actions($form, $form_state);
    $actions['submit']['#value'] = $this->t('Save offer');
    if (isset($actions['delete'])) {
      $actions['delete']['#title'] = $this->t('Delete offer');
    }
    return $actions;
  }

  /**
   * Builds the status card at the top of the sidebar.
   *
   * Rendered on the server so it is right without JavaScript; the form script
   * keeps it current while the dates change.
   */
  protected function statusCard(): array {
    /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
    $offer = $this->entity;
    $status = $offer->isNew() ? 'live' : $offer->getStatusLabel();
    $labels = [
      'live' => $this->t('Showing now'),
      'scheduled' => $this->t('Coming up'),
      'expired' => $this->t('Ended'),
      'unpublished' => $this->t('Turned off'),
    ];
    $end = $offer->getEndDate();
    $start = $offer->getStartDate();
    $details = [
      'live' => $end ? $this->t('Until @date.', ['@date' => $this->longDate($end)]) : $this->t('No end date, so it stays up until you turn it off.'),
      'scheduled' => $start ? $this->t('Goes up on @date.', ['@date' => $this->longDate($start)]) : '',
      'expired' => $end ? $this->t('Came down after @date.', ['@date' => $this->longDate($end)]) : '',
      'unpublished' => $this->t('Not showing, whatever the dates say.'),
    ];
    if ($offer->isNew()) {
      $details['live'] = $this->t('Shows as soon as you save it, with no end date.');
    }
    return [
      '#type' => 'inline_template',
      '#template' => '<div class="mna-of-status" data-status="{{ status }}" aria-live="polite"><span class="mna-of-status__label">{{ label }}</span><span class="mna-of-status__detail">{{ detail }}</span></div>',
      '#context' => [
        'status' => $status,
        'label' => $labels[$status],
        'detail' => $details[$status],
      ],
    ];
  }

  /**
   * Formats a Y-m-d date in full without shifting it across timezones.
   */
  protected function longDate(string $date): string {
    return $this->dateFormatter->format(strtotime($date . ' 12:00:00 UTC'), 'custom', 'F j, Y', 'UTC');
  }

  /**
   * Builds the "Where it shows" checkboxes.
   */
  protected function placementsElement(): array {
    /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
    $offer = $this->entity;
    $placements = $this->adapter->placements();
    $current = $offer->getSlots();

    $options = [];
    foreach ($placements as $key => $placement) {
      $options[$key] = $this->t('@label <a href=":url" target="_blank" class="mna-offers-placement__link">view page</a>', [
        '@label' => $placement['label'],
        ':url' => $placement['url'],
      ]);
    }
    // A spot that has since been removed from its page stays ticked, so saving
    // does not silently forget it.
    foreach (array_diff($current, array_keys($placements)) as $key) {
      $options[$key] = $this->t('A spot that is no longer on any page');
    }

    if (!$options) {
      return [
        '#type' => 'item',
        '#markup' => $this->t('No page has a spot for offers yet. August Ash sets these up, so ask them to add one to your offers page.'),
      ];
    }

    $default = $current;
    if ($offer->isNew() && !$default) {
      $default = [$this->busiestPlacement(array_keys($placements))];
    }
    return [
      '#type' => 'checkboxes',
      '#title' => $this->t('Pages'),
      '#title_display' => 'invisible',
      '#options' => $options,
      '#default_value' => $default,
    ];
  }

  /**
   * Picks the placement showing the most offers, the site's main offers spot.
   */
  protected function busiestPlacement(array $keys): string {
    $storage = $this->entityTypeManager->getStorage('mna_offer');
    $best = reset($keys);
    $most = -1;
    foreach ($keys as $key) {
      $count = (int) $storage->getQuery()->accessCheck(FALSE)->condition('slots', $key)->count()->execute();
      if ($count > $most) {
        $most = $count;
        $best = $key;
      }
    }
    return $best;
  }

  /**
   * {@inheritdoc}
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state) {
    parent::copyFormValuesToEntity($entity, $form, $form_state);
    $placements = $form_state->getValue('placements');
    if (is_array($placements)) {
      $entity->set('slots', array_values(array_filter($placements)));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);

    $this->adapter->validateComponentForm($this->component($form_state), $form['layout']['main']['component'], $form_state);

    $start = $this->submittedDate($form_state, 'start_date');
    $end = $this->submittedDate($form_state, 'end_date');
    if ($start !== NULL && $end !== NULL && $end < $start) {
      $form_state->setErrorByName('end_date', $this->t('The end date is before the start date, so this offer would never show. Choose an end date on or after @start.', ['@start' => $this->longDate($start)]));
    }
    return $entity;
  }

  /**
   * Returns a submitted date field as Y-m-d, or NULL when it is empty.
   *
   * The widget submits a DrupalDateTime, which is not a \DateTimeInterface.
   */
  protected function submittedDate(FormStateInterface $form_state, string $field): ?string {
    $value = $form_state->getValue([$field, 0, 'value']);
    if ($value instanceof DrupalDateTime || $value instanceof \DateTimeInterface) {
      return $value->format('Y-m-d');
    }
    return is_string($value) && $value !== '' ? substr($value, 0, 10) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    /** @var \Drupal\mna_offers\Entity\OfferInterface $offer */
    $offer = $this->entity;
    $offer->setNewRevision(TRUE);
    $offer->setRevisionCreationTime($this->time->getRequestTime());
    $offer->setRevisionUserId($this->currentUser()->id());
    // Saving is the editor's answer to whatever the migration flagged.
    $offer->set('review_note', NULL);

    $this->adapter->saveComponent($this->component($form_state), $offer);
    $status = parent::save($form, $form_state);

    $message = match ($offer->getStatusLabel()) {
      'live' => $this->t('Saved %label. It is showing on your website now.', ['%label' => $offer->label()]),
      'scheduled' => $this->t('Saved %label. It goes up on @date.', [
        '%label' => $offer->label(),
        '@date' => $this->longDate($offer->getStartDate()),
      ]),
      'expired' => $this->t('Saved %label. Its end date has passed, so it is not showing.', ['%label' => $offer->label()]),
      default => $this->t('Saved %label. It is turned off, so it is not showing.', ['%label' => $offer->label()]),
    };
    $this->messenger()->addStatus($message);
    if (!$offer->getSlots()) {
      $this->messenger()->addWarning($this->t('%label is not on any page yet, so visitors will not see it. Tick a page under "Where it shows".', ['%label' => $offer->label()]));
    }

    $form_state->setRedirectUrl($offer->toUrl('collection'));
    return $status;
  }

}
