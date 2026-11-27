<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes a DDEV container.
 *
 * DDEV's compose template sets IS_DDEV_PROJECT=true in every web container.
 *
 * @see https://github.com/ddev/ddev/blob/main/pkg/ddevapp/app_compose_template.yaml
 */
final class DdevDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'ddev';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'DDEV';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    if (strtolower((string) $this->variables->get('IS_DDEV_PROJECT')) !== 'true') {
      return NULL;
    }
    return $this->result('ddev', EnvironmentType::Local, 'IS_DDEV_PROJECT');
  }

}
