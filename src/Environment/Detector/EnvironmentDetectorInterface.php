<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;

/**
 * Recognizes one hosting platform or local tool from the process environment.
 *
 * Register an implementation as a service tagged "environment_guard.detector"
 * with a priority; higher priorities are asked first. A detector must read
 * only the process environment or settings.php, never the database or
 * configuration: a database copied from production must not be able to
 * change the answer.
 */
interface EnvironmentDetectorInterface {

  /**
   * A machine name, such as "pantheon".
   */
  public function id(): string;

  /**
   * A human-readable platform name, such as "Pantheon".
   */
  public function label(): string;

  /**
   * Detects the environment.
   *
   * @return \Drupal\environment_guard\Environment\Environment|null
   *   The environment, or NULL when this platform is not present.
   */
  public function detect(): ?Environment;

}
