<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Core\Extension\ModuleExtensionList;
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
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ModuleExtensionList $moduleList,
    protected CloneMarker $marker,
  ) {}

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
