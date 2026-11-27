<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes Platform.sh and Upsun from PLATFORM_ENVIRONMENT_TYPE.
 *
 * Both products use the same variables. A value other than the three
 * documented ones is treated as development, because the platform is present
 * and has not said "production".
 *
 * @see https://developer.upsun.com/docs/development/variables/use-variables
 */
final class PlatformShDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'platformsh';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Platform.sh / Upsun';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $type_name = $this->variables->get('PLATFORM_ENVIRONMENT_TYPE');
    if ($type_name === NULL) {
      return NULL;
    }
    $type = match (strtolower($type_name)) {
      'production' => EnvironmentType::Production,
      'staging' => EnvironmentType::Staging,
      default => EnvironmentType::Development,
    };
    $name = $this->variables->get('PLATFORM_ENVIRONMENT') ?? $this->variables->get('PLATFORM_BRANCH') ?? $type_name;
    return $this->result($name, $type, 'PLATFORM_ENVIRONMENT_TYPE');
  }

}
