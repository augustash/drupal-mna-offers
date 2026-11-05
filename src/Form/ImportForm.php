<?php

namespace Drupal\mna_offers\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\mna_offers\Import\OfferImporter;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows what importing each page would do, and imports the pages chosen.
 */
class ImportForm extends FormBase {

  /**
   * The importer.
   */
  protected OfferImporter $importer;

  /**
   * The site adapter.
   */
  protected ComponentAdapterInterface $adapter;

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = new static();
    $instance->importer = $container->get('mna_offers.importer');
    $instance->adapter = $container->get('mna_offers.adapter');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'mna_offers_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#attached']['library'][] = 'mna_offers/admin';
    $form['#attributes']['class'][] = 'mna-offers-import';
    $name = $this->adapter->componentName();

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('These pages show @names typed straight into the page. Migrating a page copies each one into Content › Offers and puts an "Offers" spot where they were, so the page looks the same and every offer can be scheduled from one screen. Nothing is deleted, and "Return offers to this page" undoes it.', ['@names' => $name . 's']),
    ];

    $form['notes'] = $this->notes();

    $plan = $this->importer->plan();

    if (!$plan) {
      $form['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('No page has @names left to migrate.', ['@names' => $name . 's']),
        '#attributes' => ['class' => ['mna-offers-import__empty']],
      ];
    }

    $form['pages'] = ['#tree' => TRUE];
    foreach ($plan as $nid => $page) {
      $form['pages'][$nid] = $this->pageElement($page);
    }

    if ($plan) {
      $form['combine'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Combine offers that are word-for-word the same on several pages'),
        '#description' => $this->t('They become one offer shown on each of those pages, so editing it once updates all of them.'),
        '#default_value' => TRUE,
      ];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Migrate selected pages'),
        '#button_type' => 'primary',
      ];
    }

    $form['imported'] = $this->importedTable();

    return $form;
  }

  /**
   * Builds the checkbox and outcome table for one page.
   */
  protected function pageElement(array $page): array {
    $element = [
      '#type' => 'container',
      '#attributes' => ['class' => ['mna-offers-import__page']],
    ];
    $count = count($page['items']);
    $label = $this->t('<a href=":url" target="_blank">@title</a> <span class="mna-offers-import__meta">@path, @count</span>', [
      ':url' => $page['url'],
      '@title' => $page['title'],
      '@path' => $page['url'],
      '@count' => $this->formatPlural($count, '1 offer', '@count offers'),
    ]);
    if (!$page['published']) {
      $label = $this->t('@label <span class="mna-offers-status mna-offers-status--unpublished">Unpublished page</span>', ['@label' => $label]);
    }
    $element['import'] = [
      '#type' => 'checkbox',
      '#title' => $label,
      '#default_value' => (bool) $page['suggested'],
    ];
    if (!$page['suggested']) {
      $element['import']['#description'] = $page['published']
        ? $this->t('Not ticked because this does not look like an offers page. Tick it if the dealer should manage these as offers.')
        : $this->t('Not ticked because the page is unpublished.');
    }

    $rows = [];
    $keep = [];
    foreach ($page['items'] as $item) {
      $rows[] = [
        'title' => $item['title'] !== '' ? $item['title'] : $this->t('(no title)'),
        'expiration' => $item['expiration'] === NULL ? '—' : ($item['from_description'] ? $this->t('In the description: “@text”', ['@text' => $item['expiration']]) : $item['expiration']),
        'outcome' => ['data' => $this->outcome($item)],
      ];
      if ($item['outcome'] === 'expired') {
        $keep[$item['key']] = $this->t('Take down "@title"', ['@title' => $item['title']]);
      }
    }
    $element['items'] = [
      '#type' => 'table',
      '#header' => [$this->t('Offer'), $this->t('Printed expiry'), $this->t('After migrating')],
      '#rows' => $rows,
      '#attributes' => ['class' => ['mna-offers-import__items']],
    ];
    if ($keep) {
      $all = count($keep) === count($page['items']);
      $element['take_down'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Offers whose date has passed'),
        '#description' => $all
          ? $this->t('Every offer on this page has passed its printed date. They keep showing after migrating, as they do today, unless ticked here; taking them all down leaves the page with no offers.')
          : $this->t('These are on the page today although their printed date has passed. They keep showing after migrating unless ticked here.'),
        '#options' => $keep,
        '#states' => [
          'visible' => [':input[name="pages[' . $page['nid'] . '][import]"]' => ['checked' => TRUE]],
        ],
      ];
    }
    return $element;
  }

  /**
   * Describes an item's outcome in one phrase with a status pill.
   */
  protected function outcome(array $item): array {
    $date = $item['end_date'] ? $this->formatDate($item['end_date']) : '';
    [$status, $text] = match ($item['outcome']) {
      'show' => ['live', $this->t('Keeps showing, no end date')],
      'ends' => ['live', $this->t('Keeps showing until @date', ['@date' => $date])],
      'assumed' => [
        'review',
        $this->t('Keeps showing until @date, but the year was guessed, so check it', ['@date' => $date]),
      ],
      'check' => ['review', $this->t('Keeps showing, but no date could be read, so check it afterwards')],
      'expired' => [
        'review',
        $this->t('Keeps showing, but its date (@date) has passed, so check it', ['@date' => $date]),
      ],
      'hidden' => ['unpublished', $this->t('Stays hidden, as it is unpublished on the page')],
    };
    $build = [
      '#type' => 'inline_template',
      '#template' => '<span class="mna-offers-status mna-offers-status--{{ status }}">{{ text }}</span>{% if dup %} <span class="mna-offers-import__meta">{{ dup }}</span>{% endif %}',
      '#context' => [
        'status' => $status,
        'text' => $text,
        'dup' => $item['duplicate_of'] ? $this->t('Same as an offer on @page', ['@page' => $item['duplicate_of']]) : '',
      ],
    ];
    return $build;
  }

  /**
   * Lists pages already imported, with a way to return their offers.
   */
  protected function importedTable(): array {
    $records = $this->importer->importedPages();
    if (!$records) {
      return [];
    }
    $rows = [];
    foreach ($records as $nid => $record) {
      $rows[] = [
        [
          'data' => [
            '#type' => 'link',
            '#title' => $record['title'],
            '#url' => Url::fromRoute('entity.node.canonical', ['node' => $nid]),
          ],
        ],
        $this->dateFormatter->format($record['time'], 'short'),
        count($record['created']),
        [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Return offers to this page'),
            '#url' => Url::fromRoute('mna_offers.return', ['node' => $nid]),
          ],
        ],
      ];
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Already migrated'),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Page'), $this->t('Migrated'), $this->t('Offers created'), ''],
        '#rows' => $rows,
      ],
    ];
  }

  /**
   * Lists what is particular about offers on this site.
   */
  protected function notes(): array {
    $items = [];
    foreach ($this->adapter->notes() as $note) {
      $items[] = [
        '#markup' => $note['message'],
        '#wrapper_attributes' => ['class' => ['mna-offers-note', 'mna-offers-note--' . $note['type']]],
      ];
    }
    return [
      '#theme' => 'item_list',
      '#title' => $this->t('On this site'),
      '#items' => $items,
      '#attributes' => ['class' => ['mna-offers-notes']],
    ];
  }

  /**
   * Formats a Y-m-d date for display without shifting it across timezones.
   */
  protected function formatDate(string $date): string {
    return $this->dateFormatter->format(strtotime($date . ' 12:00:00 UTC'), 'custom', 'M j, Y', 'UTC');
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $chosen = array_filter($form_state->getValue('pages') ?? [], fn($page) => !empty($page['import']));
    if (!$chosen) {
      $form_state->setErrorByName('pages', $this->t('Tick at least one page to migrate.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $keep = [];
    $nids = [];
    foreach ($form_state->getValue('pages') ?? [] as $nid => $page) {
      if (empty($page['import'])) {
        continue;
      }
      $nids[] = (int) $nid;
      $keep = array_merge($keep, array_values(array_filter($page['take_down'] ?? [])));
    }
    $options = [
      'take_down' => $keep,
      'combine' => (bool) $form_state->getValue('combine'),
    ];

    $batch = (new BatchBuilder())
      ->setTitle($this->t('Migrating offers'))
      ->setFinishCallback([OfferImporter::class, 'batchFinished']);
    foreach ($nids as $nid) {
      $batch->addOperation([OfferImporter::class, 'batchImport'], [$nid, $options]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('mna_offers.import');
  }

}
