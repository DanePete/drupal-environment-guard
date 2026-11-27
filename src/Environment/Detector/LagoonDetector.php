<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes Lagoon (amazee.io) from LAGOON_ENVIRONMENT_TYPE.
 *
 * Lagoon has two hosted types, production and development; local Lagoon
 * stacks set "local".
 *
 * @see https://docs.lagoon.sh/concepts-advanced/environment-types
 */
final class LagoonDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'lagoon';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Lagoon';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $type_name = $this->variables->get('LAGOON_ENVIRONMENT_TYPE');
    if ($type_name === NULL) {
      return NULL;
    }
    $type = match (strtolower(trim($type_name))) {
      'production' => EnvironmentType::Production,
      'local' => EnvironmentType::Local,
      default => EnvironmentType::Development,
    };
    $name = $this->variables->get('LAGOON_ENVIRONMENT') ?? $this->variables->get('LAGOON_GIT_BRANCH') ?? $type_name;
    return $this->result($name, $type, 'LAGOON_ENVIRONMENT_TYPE');
  }

}
