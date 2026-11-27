<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * Reads process environment variables.
 *
 * A seam of its own so detectors stay pure and tests can describe any host
 * without touching the real process environment.
 */
interface EnvironmentVariablesInterface {

  /**
   * Returns a variable's value, or NULL when it is not set or empty.
   *
   * @param string $name
   *   The variable name.
   */
  public function get(string $name): ?string;

}
