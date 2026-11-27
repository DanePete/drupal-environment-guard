<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

use Drupal\environment_guard\Environment\Environment;

/**
 * Maps the environment in force to the policy that applies.
 */
interface PolicyResolverInterface {

  /**
   * Returns the policy in force, or NULL on production.
   *
   * Every enforcement point calls this first and returns untouched on NULL,
   * which is what keeps production provably unchanged.
   */
  public function getActivePolicy(): ?Policy;

  /**
   * Returns the policy for an environment, or NULL for production.
   */
  public function getPolicyFor(Environment $environment): ?Policy;

  /**
   * Forgets memoized policies, after a configuration change.
   */
  public function reset(): void;

}
