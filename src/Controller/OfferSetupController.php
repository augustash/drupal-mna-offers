<?php

namespace Drupal\mna_offers\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\mna_offers\Import\OfferImporter;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Offers setup, for the people who install and maintain the module.
 *
 * Dealer staff never come here: they use Content › Offers. This page tells
 * August Ash how offers behave on this particular site and leads to the
 * one-time migration of the offers already typed into pages. It saves nothing,
 * because the dealer sites lock configuration against web requests.
 */
class OfferSetupController extends ControllerBase {

  /**
   * The site adapter.
   */
  protected ComponentAdapterInterface $adapter;

  /**
   * The importer.
   */
  protected OfferImporter $importer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->adapter = $container->get('mna_offers.adapter');
    $instance->importer = $container->get('mna_offers.importer');
    return $instance;
  }

  /**
   * Builds the setup page.
   */
  public function page(): array {
    $build['#attached']['library'][] = 'mna_offers/admin';

    $items = [];
    $items[] = [
      '#markup' => $this->t("This is a @generation site: an offer is the site's own @name, so it looks exactly like the ones already on its pages.", [
        '@generation' => $this->adapter->id() === 'exo' ? $this->t('eXo / Layout Builder') : $this->t('Paragraphs'),
        '@name' => $this->adapter->componentName(),
      ]),
      '#wrapper_attributes' => ['class' => ['mna-offers-note', 'mna-offers-note--status']],
    ];
    foreach ($this->adapter->notes() as $note) {
      $items[] = [
        '#markup' => $note['message'],
        '#wrapper_attributes' => ['class' => ['mna-offers-note', 'mna-offers-note--' . $note['type']]],
      ];
    }
    $build['notes'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('How offers behave on this site'),
      '#items' => $items,
      '#attributes' => ['class' => ['mna-offers-notes']],
    ];

    $pending = count($this->adapter->findImportablePages());
    $imported = $this->importer->importedPages();
    $build['migrate'] = [
      '#type' => 'details',
      '#title' => $this->t('Migrate existing offers'),
      '#open' => TRUE,
    ];
    $build['migrate']['status'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $pending
        ? $this->formatPlural($pending, '1 page still shows offers typed straight into it.', '@count pages still show offers typed straight into them.')
        : $this->t('No page has offers left to migrate.'),
    ];
    if ($imported) {
      $build['migrate']['done'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->formatPlural(count($imported),
          '1 page has been migrated. It can be returned from the Migrate tab.',
          '@count pages have been migrated. Any of them can be returned from the Migrate tab.'),
      ];
    }
    $build['migrate']['link'] = [
      '#type' => 'link',
      '#title' => $pending ? $this->t('Review and migrate') : $this->t('Open the Migrate tab'),
      '#url' => Url::fromRoute('mna_offers.import'),
      '#attributes' => ['class' => array_values(array_filter(['button', $pending ? 'button--primary' : NULL]))],
    ];

    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
