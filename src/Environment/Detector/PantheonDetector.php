<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes Pantheon from PANTHEON_ENVIRONMENT.
 *
 * Pantheon names three fixed environments (dev, test, live); anything else is
 * a Multidev. Lando's Pantheon recipe sets the variable to "lando".
 *
 * @see https://docs.pantheon.io/guides/environment-configuration/environment-indicator
 * @see https://docs.lando.dev/plugins/pantheon/environment.html
 */
final class PantheonDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'pantheon';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Pantheon';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $name = $this->variables->get('PANTHEON_ENVIRONMENT');
    if ($name === NULL) {
      return NULL;
    }
    $type = match (strtolower($name)) {
      'live' => EnvironmentType::Production,
      'test' => EnvironmentType::Staging,
      'lando' => EnvironmentType::Local,
      default => EnvironmentType::Development,
    };
    return $this->result($name, $type, 'PANTHEON_ENVIRONMENT');
  }

}
