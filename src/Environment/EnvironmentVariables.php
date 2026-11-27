<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * Reads variables from the PHP process.
 *
 * Hosts differ in where they expose variables: some only populate $_SERVER
 * or $_ENV (PHP-FPM with clear_env, variables_order without "E"), some only
 * getenv(). All three are consulted so detection does not depend on PHP ini
 * settings.
 */
final class EnvironmentVariables implements EnvironmentVariablesInterface {

  /**
   * {@inheritdoc}
   */
  public function get(string $name): ?string {
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
      $value = $_SERVER[$name] ?? $_ENV[$name] ?? NULL;
    }
    if (!is_scalar($value)) {
      return NULL;
    }
    $value = trim((string) $value);
    return $value === '' ? NULL : $value;
  }

}
