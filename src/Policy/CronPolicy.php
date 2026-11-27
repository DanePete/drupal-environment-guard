<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * The cron and queue part of a policy.
 */
final class CronPolicy {

  /**
   * Modules whose hook_cron() implementations are skipped.
   */
  public readonly PatternList $disabledModules;

  /**
   * Queue worker plugin IDs that are suspended.
   */
  public readonly PatternList $disabledQueues;

  /**
   * Constructs a CronPolicy.
   *
   * @param list<string> $disabledModules
   *   Module name patterns.
   * @param list<string> $disabledQueues
   *   Queue worker ID patterns.
   * @param bool $exceptCore
   *   Whether modules shipped with Drupal core are never matched. Used by the
   *   lockdown policy, so core housekeeping (cache and temporary file
   *   clean-up, log trimming) keeps running while integrations stop.
   * @param bool $quarantineAfterClone
   *   Whether every cron job and queue outside core is held while the
   *   database's arrival from another environment is unacknowledged. A copy
   *   brings the source's queued work with it (order exports, CRM syncs,
   *   queued mail); this keeps the first cron run on the copy from
   *   processing it before anyone has looked.
   */
  public function __construct(
    array $disabledModules = [],
    array $disabledQueues = [],
    public readonly bool $exceptCore = FALSE,
    public readonly bool $quarantineAfterClone = TRUE,
  ) {
    $this->disabledModules = new PatternList($disabledModules);
    $this->disabledQueues = new PatternList($disabledQueues);
  }

  /**
   * Whether nothing is disabled.
   */
  public function isEmpty(): bool {
    return $this->disabledModules->isEmpty() && $this->disabledQueues->isEmpty();
  }

}
