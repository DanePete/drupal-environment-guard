<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes Acquia Cloud Platform and Site Factory.
 *
 * Acquia documents AH_PRODUCTION=1 on production and AH_NON_PRODUCTION=1
 * elsewhere, which settle the question when present. The environment name
 * patterns follow Acquia's own detector package, extended with the Site
 * Factory update environments (01devup, 01testup, 01update) that it leaves
 * unclassified. An unrecognized name on Acquia counts as development: the
 * production marker is missing, so this is not production.
 *
 * @see https://docs.acquia.com/md/acquia-cloud-platform/using-environment-variables
 * @see https://github.com/acquia/drupal-environment-detector/blob/main/src/EnvironmentNames.php
 */
final class AcquiaDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'acquia';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Acquia';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $name = $this->variables->get('AH_SITE_ENVIRONMENT');
    $production = $this->variables->get('AH_PRODUCTION') === '1';
    $non_production = $this->variables->get('AH_NON_PRODUCTION') === '1';
    if ($name === NULL && !$production && !$non_production) {
      return NULL;
    }
    $name ??= $production ? 'prod' : 'acquia';
    $lower = strtolower($name);

    if ($lower === 'lando') {
      return $this->result($name, EnvironmentType::Local, 'AH_SITE_ENVIRONMENT');
    }
    $named = $this->classifyName($lower);
    if ($non_production) {
      // The platform says this is not production, whatever the name says.
      $type = $named === EnvironmentType::Production ? EnvironmentType::Development : $named;
      return $this->result($name, $type, 'AH_NON_PRODUCTION');
    }
    if ($production) {
      return $this->result($name, EnvironmentType::Production, 'AH_PRODUCTION');
    }
    return $this->result($name, $named, 'AH_SITE_ENVIRONMENT');
  }

  /**
   * Classifies an Acquia environment name.
   */
  private function classifyName(string $name): EnvironmentType {
    return match (TRUE) {
      $name === 'prod' || preg_match('/^\d*live$/', $name) === 1 => EnvironmentType::Production,
      $name === 'stg' || $name === 'stage' || preg_match('/^\d*test$/', $name) === 1 => EnvironmentType::Staging,
      default => EnvironmentType::Development,
    };
  }

}
