<?php

namespace Drupal\mna_offers\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\mna_offers\Import\OfferImporter;
use Drupal\mna_offers\Site\ComponentAdapterInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms putting a page's offers back as ordinary page content.
 */
class ReturnToPageForm extends ConfirmFormBase {

  /**
   * The page.
   */
  protected ?NodeInterface $node = NULL;

  /**
   * The importer.
   */
  protected OfferImporter $importer;

  /**
   * The site adapter.
   */
  protected ComponentAdapterInterface $adapter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = new static();
    $instance->importer = $container->get('mna_offers.importer');
    $instance->adapter = $container->get('mna_offers.adapter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'mna_offers_return_to_page';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL) {
    // Only a migrated page has offers to return; any other would report
    // "returned 0 spots" and change nothing.
    if (!$node || !isset($this->importer->importedPages()[$node->id()])) {
      throw new NotFoundHttpException();
    }
    $this->node = $node;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Return the offers on %page to the page?', ['%page' => $this->node->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The offers shown on this page go back into it as ordinary @names, as they are now, including any edits made since the import. Offers the import created are removed from Content › Offers unless another page still shows them. Scheduling stops applying to this page.', [
      '@names' => $this->adapter->componentName() . 's',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Return offers to the page');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('mna_offers.import');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $count = $this->importer->returnPage((int) $this->node->id());
    $this->messenger()->addStatus($this->formatPlural($count, 'Returned the offers in 1 spot to %page.', 'Returned the offers in @count spots to %page.', ['%page' => $this->node->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
