<?php

namespace Drupal\mna_offers\Site;

/**
 * Picks the adapter for the generation of site this is.
 */
class AdapterFactory {

  /**
   * Constructs the factory.
   */
  public function __construct(
    protected ParagraphCouponAdapter $paragraphs,
    protected ExoOfferAdapter $exo,
    protected UnsupportedAdapter $unsupported,
  ) {}

  /**
   * Returns the adapter that applies to this site.
   */
  public function get(): ComponentAdapterInterface {
    // eXo is checked first: an eXo site can still have the paragraphs module
    // enabled for something unrelated, but never the other way round.
    if ($this->exo->isSupported()) {
      return $this->exo;
    }
    if ($this->paragraphs->isSupported()) {
      return $this->paragraphs;
    }
    return $this->unsupported;
  }

}
