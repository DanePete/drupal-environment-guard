<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\environment_guard\Environment\Environment;

/**
 * Dispatched when the guard stops or changes something.
 *
 * Subscribe to send alerts or keep an audit trail. The item never contains
 * personal data: it is a mail ID ("module:key"), a host, a module name, a
 * queue ID or a route name.
 *
 * @see \Drupal\environment_guard\Event\EnvironmentGuardEvents::ENFORCED
 */
final class EnforcementEvent extends Event {

  /**
   * Constructs an EnforcementEvent.
   *
   * @param string $category
   *   One of the ActivityRecorder::* category constants.
   * @param string $item
   *   What was affected.
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment in force.
   */
  public function __construct(
    public readonly string $category,
    public readonly string $item,
    public readonly Environment $environment,
  ) {}

}
