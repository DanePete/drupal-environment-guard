<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * Answers "which environment is this?" from the runtime only.
 */
interface EnvironmentResolverInterface {

  /**
   * Returns the environment in force.
   */
  public function getEnvironment(): Environment;

  /**
   * Returns the decision with its evidence.
   */
  public function getDetection(): Detection;

  /**
   * Returns the registered detectors, in the order they are asked.
   *
   * @return list<\Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface>
   *   The detectors.
   */
  public function getDetectors(): array;

  /**
   * Forgets the memoized answer, for tests and long-running processes.
   */
  public function reset(): void;

}
