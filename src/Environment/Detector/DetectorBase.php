<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Environment\EnvironmentVariablesInterface;

/**
 * Shared plumbing for the built-in detectors.
 */
abstract class DetectorBase implements EnvironmentDetectorInterface {

  /**
   * Constructs a detector.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentVariablesInterface $variables
   *   The process environment.
   */
  public function __construct(
    protected EnvironmentVariablesInterface $variables,
  ) {}

  /**
   * Builds the result.
   */
  protected function result(string $name, EnvironmentType $type, string $variable): Environment {
    return new Environment($name, $type, $this->id(), $variable);
  }

}
