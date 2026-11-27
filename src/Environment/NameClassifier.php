<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * Turns an environment name into a type.
 *
 * Used for names given in settings.php or read from a site-defined variable.
 * Platform detectors know their own naming scheme and do not use this. A name
 * that is not recognized stays unknown on purpose: guessing "production" for
 * an unfamiliar name would disarm the guard on the copies it exists for.
 */
final class NameClassifier {

  /**
   * Built-in names, lower case.
   *
   * @var array<string, \Drupal\environment_guard\Environment\EnvironmentType>
   */
  private const BUILT_IN = [
    'production' => EnvironmentType::Production,
    'prod' => EnvironmentType::Production,
    'live' => EnvironmentType::Production,
    'staging' => EnvironmentType::Staging,
    'stage' => EnvironmentType::Staging,
    'stg' => EnvironmentType::Staging,
    'test' => EnvironmentType::Staging,
    'testing' => EnvironmentType::Staging,
    'qa' => EnvironmentType::Staging,
    'uat' => EnvironmentType::Staging,
    'preprod' => EnvironmentType::Staging,
    'pre-production' => EnvironmentType::Staging,
    'development' => EnvironmentType::Development,
    'develop' => EnvironmentType::Development,
    'dev' => EnvironmentType::Development,
    'sandbox' => EnvironmentType::Development,
    'preview' => EnvironmentType::Development,
    'review' => EnvironmentType::Development,
    'local' => EnvironmentType::Local,
    'localhost' => EnvironmentType::Local,
  ];

  /**
   * Site-specific names from settings.php, lower case.
   *
   * @var array<string, \Drupal\environment_guard\Environment\EnvironmentType>
   */
  private array $extra = [];

  /**
   * Constructs a NameClassifier.
   *
   * @param array<mixed> $extra
   *   Name to type value pairs, from $settings['environment_guard']['types'].
   *   Entries with an invalid type are ignored.
   */
  public function __construct(array $extra = []) {
    foreach ($extra as $name => $type) {
      if (is_string($name) && is_string($type) && ($case = EnvironmentType::tryFrom(strtolower($type)))) {
        $this->extra[strtolower(trim($name))] = $case;
      }
    }
  }

  /**
   * Classifies a name.
   *
   * @param string $name
   *   The environment name.
   *
   * @return \Drupal\environment_guard\Environment\EnvironmentType
   *   The type, or Unknown when the name is not recognized.
   */
  public function classify(string $name): EnvironmentType {
    $name = strtolower(trim($name));
    return $this->extra[$name] ?? self::BUILT_IN[$name] ?? EnvironmentType::Unknown;
  }

}
