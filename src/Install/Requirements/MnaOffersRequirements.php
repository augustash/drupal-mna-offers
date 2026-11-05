<?php

namespace Drupal\mna_offers\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * Install-time requirements on Drupal 11.3 and later.
 *
 * Older cores never load this class and run mna_offers_requirements() instead.
 */
class MnaOffersRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    // Core loads this file on its own, before the module is installed.
    require_once __DIR__ . '/../../../mna_offers.install';
    return _mna_offers_component_requirement(RequirementSeverity::Error);
  }

}
