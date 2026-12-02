<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\Policy;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Answers "may this cron job or queue run here?".
 *
 * A cron job or queue is held when the policy lists it, or, while a database
 * copy is unacknowledged and the policy quarantines copies, when it is not
 * part of core. Core housekeeping (caches, temporary files, logs) always
 * runs in quarantine and lockdown.
 */
final class CronGate {

  /**
   * Constructs a CronGate.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module extension list, to tell core modules apart.
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler, to know about cron runners the gate cannot reach.
   * @param bool $cronGuardAttached
   *   Whether the cron service received the filtering module handler; the
   *   environment_guard.cron_guard_attached container parameter.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ModuleExtensionList $moduleList,
    protected CloneMarker $marker,
    protected ModuleHandlerInterface $moduleHandler,
    protected bool $cronGuardAttached,
  ) {}

  /**
   * Whether this site's cron jobs pass through the gate at all.
   *
   * They do not when another module replaced the cron service, and not for
   * the jobs Ultimate Cron runs, which call each hook_cron() directly. The
   * gate still answers skipsModule() as the policy asks, but nothing acts on
   * the answer, so whatever describes the site must not say that cron jobs
   * are skipped or held. Queues are unaffected: their workers are stood in
   * for one by one, whoever runs them.
   */
  public function filtersCronJobs(): bool {
    return $this->cronGuardAttached && !$this->moduleHandler->moduleExists('ultimate_cron');
  }

  /**
   * Whether a module's hook_cron() implementations are skipped.
   */
  public function skipsModule(string $module): bool {
    // The guard's own cron keeps the clone marker current; skipping it would
    // hide the evidence the check relies on.
    if ($module === 'environment_guard') {
      return FALSE;
    }
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL) {
      return FALSE;
    }
    if ($policy->cron->disabledModules->matches($module) && !($policy->cron->exceptCore && $this->isCore($module))) {
      return TRUE;
    }
    return $this->isQuarantined($policy) && !$this->isCore($module);
  }

  /**
   * Whether a queue worker is suspended.
   *
   * @param string $plugin_id
   *   The queue worker plugin ID.
   * @param string $provider
   *   The module that provides the worker.
   */
  public function suspendsQueue(string $plugin_id, string $provider): bool {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL) {
      return FALSE;
    }
    if ($policy->cron->disabledQueues->matches($plugin_id) && !($policy->cron->exceptCore && $this->isCore($provider))) {
      return TRUE;
    }
    return $this->isQuarantined($policy) && !$this->isCore($provider);
  }

  /**
   * Whether work outside core is held because of an unacknowledged copy.
   */
  public function isQuarantined(?Policy $policy = NULL): bool {
    $policy ??= $this->policies->getActivePolicy();
    return $policy !== NULL && $policy->cron->quarantineAfterClone && $this->marker->isUnacknowledged();
  }

  /**
   * Whether a module (or "core", for core's own workers) ships with core.
   */
  public function isCore(string $module): bool {
    if ($module === 'core') {
      return TRUE;
    }
    if (!$this->moduleList->exists($module)) {
      return FALSE;
    }
    return str_starts_with($this->moduleList->getPath($module), 'core/');
  }

}
