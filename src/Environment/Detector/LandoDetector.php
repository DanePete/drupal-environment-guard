<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes a Lando container.
 *
 * Lando sets LANDO=ON in every service it starts.
 *
 * @see https://docs.lando.dev/config/env.html
 */
final class LandoDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'lando';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Lando';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    if (strtoupper((string) $this->variables->get('LANDO')) !== 'ON') {
      return NULL;
    }
    return $this->result('lando', EnvironmentType::Local, 'LANDO');
  }

}
