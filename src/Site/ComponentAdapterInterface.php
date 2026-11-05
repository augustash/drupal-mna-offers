<?php

namespace Drupal\mna_offers\Site;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\mna_offers\Entity\OfferInterface;
use Drupal\mna_offers\PlacementRenderer;
use Drupal\node\NodeInterface;

/**
 * Knows how offers are stored, edited and placed on one generation of site.
 *
 * The dealer fleet has two generations that express the same idea differently:
 * a `coupon` paragraph inside page bodies, or a `mna_theme_offer` eXo component
 * inside Layout Builder sections. Everything generation-specific lives behind
 * this interface so the offer entity, its forms and the import never branch.
 */
interface ComponentAdapterInterface {

  /**
   * Machine name of the generation: 'paragraphs', 'exo' or 'unsupported'.
   */
  public function id(): string;

  /**
   * Whether this site has the component offers are built from.
   */
  public function isSupported(): bool;

  /**
   * What editors on this site call one offer, for use in sentences.
   */
  public function componentName(): string;

  /**
   * Returns the text an offer should be listed under.
   */
  public function componentLabel(ContentEntityInterface $component): string;

  /**
   * Creates an empty component for a new offer.
   */
  public function createComponent(): ContentEntityInterface;

  /**
   * Adds the component's own fields to the offer form.
   *
   * @return array
   *   The subform, built with the site's own widgets for the component.
   */
  public function buildComponentForm(ContentEntityInterface $component, array $element, FormStateInterface $form_state): array;

  /**
   * Copies submitted values onto the component and validates them.
   */
  public function validateComponentForm(ContentEntityInterface $component, array &$element, FormStateInterface $form_state): void;

  /**
   * Saves a component as a new revision owned by the offer.
   */
  public function saveComponent(ContentEntityInterface $component, OfferInterface $offer): void;

  /**
   * Updates anything on the component that describes the end date.
   */
  public function applyEndDate(OfferInterface $offer, ?string $previous_end_date): void;

  /**
   * Renders one offer exactly as the site renders its own component.
   *
   * @param \Drupal\mna_offers\Entity\OfferInterface $offer
   *   The offer.
   * @param \Drupal\node\NodeInterface|null $host
   *   The page it shows on, if any.
   * @param string $region
   *   The layout region it shows in, on sites that have them.
   */
  public function renderOffer(OfferInterface $offer, ?NodeInterface $host = NULL, string $region = 'content'): array;

  /**
   * Shows a node to $callback with its spots holding the running offers.
   *
   * For code that reads a page's own content rather than its rendered build,
   * such as the smart image tokens, so it finds the offers where visitors see
   * them. The node is put back afterwards and never saved.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param \Drupal\mna_offers\PlacementRenderer $renderer
   *   The placement renderer.
   * @param callable $callback
   *   Called with the node.
   *
   * @return mixed
   *   What $callback returns, or NULL without calling it when the page has no
   *   Offers spot.
   */
  public function withOffersInPlace(NodeInterface $node, PlacementRenderer $renderer, callable $callback): mixed;

  /**
   * Returns every place on the site that shows offers.
   *
   * @return array
   *   Keyed by placement key, each with 'label', 'node' (id) and 'url'.
   */
  public function placements(): array;

  /**
   * Finds pages that still show offers as ordinary page content.
   *
   * @return array
   *   Keyed by node id. Each entry has 'node' and 'runs'; each run is a list of
   *   component entities that sit next to each other on the page.
   */
  public function findImportablePages(): array;

  /**
   * Moves a page's offers into placements, one placement per run.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param callable $make_offers
   *   Called with (array $components, string $placement_key) for each run.
   *
   * @return string[]
   *   The placement keys created, in page order.
   */
  public function replaceRunsWithPlacements(NodeInterface $node, callable $make_offers): array;

  /**
   * Puts offers back onto a page as ordinary components.
   *
   * Offers not showing today go back unpublished, since a page has no dates.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page.
   * @param array $offers_by_placement
   *   Offers keyed by placement key, in display order.
   *
   * @return string[]
   *   The keys of the placements found on the page and replaced.
   */
  public function returnPlacementsToPage(NodeInterface $node, array $offers_by_placement): array;

  /**
   * Copies a component so it can move between a page and an offer.
   *
   * The copy is a new entity holding the same files, and it must not look like
   * one that just had files uploaded: File (Field) Paths moves the files of a
   * new entity into its configured folder, which would change image URLs on
   * every page that uses them.
   */
  public function duplicateComponent(ContentEntityInterface $component): ContentEntityInterface;

  /**
   * Returns a fingerprint of a component's content, ignoring ids.
   */
  public function fingerprint(ContentEntityInterface $component): string;

  /**
   * Returns the image file an offer shows, for previews in the admin.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file, or NULL when the offer has no image.
   */
  public function componentImage(ContentEntityInterface $component);

  /**
   * Returns the free-text expiry line stored on a component, if any.
   */
  public function expirationText(ContentEntityInterface $component): ?string;

  /**
   * Returns the component's main body text, if it has one.
   */
  public function descriptionText(ContentEntityInterface $component): ?string;

  /**
   * Whether the component's editors can print an expiry line on this site.
   */
  public function hasExpirationLine(): bool;

  /**
   * Makes the site ready to show offers; safe to run repeatedly.
   *
   * @return string[]
   *   Messages describing what changed.
   */
  public function install(): array;

  /**
   * Plain-language facts about this site that change how offers behave.
   *
   * @return array
   *   A list of ['type' => 'status'|'warning', 'message' => string].
   */
  public function notes(): array;

}
