<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Event;

/**
 * Event names dispatched by Environment Guard.
 */
final class EnvironmentGuardEvents {

  /**
   * Something was blocked, rerouted, suspended, skipped or refused.
   *
   * @see \Drupal\environment_guard\Event\EnforcementEvent
   */
  public const ENFORCED = 'environment_guard.enforced';

}
