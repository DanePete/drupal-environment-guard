<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Component\Plugin\Discovery\CachedDiscoveryInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Mail\MailGuard;

/**
 * Decorates the queue worker manager to suspend workers per environment.
 *
 * Decorating the manager, rather than the cron service, covers every runner
 * that gets its workers here: core cron, drush queue:run, and contrib queue
 * runners. Advanced Queue has its own runners; AdvancedQueueGuardSubscriber
 * holds those. Definitions are returned unchanged, so listings still show the
 * truth; only the worker handed out for a suspended queue is replaced.
 * Mailgun's send queue, which holds mail no other guard sees, gets a worker
 * that applies the mail policy first.
 */
final class GuardedQueueWorkerManager implements QueueWorkerManagerInterface, CachedDiscoveryInterface {

  /**
   * Constructs a GuardedQueueWorkerManager.
   *
   * @param \Drupal\Core\Queue\QueueWorkerManagerInterface $inner
   *   The real manager.
   * @param \Drupal\environment_guard\Cron\CronGate $gate
   *   The cron gate.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\environment_guard\Mail\MailGuard $mailGuard
   *   The mail guard.
   */
  public function __construct(
    protected QueueWorkerManagerInterface $inner,
    protected CronGate $gate,
    protected ActivityRecorder $activity,
    protected EnvironmentResolverInterface $environmentResolver,
    protected MailGuard $mailGuard,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param string $plugin_id
   *   The queue worker ID.
   * @param array<mixed> $configuration
   *   The configuration.
   */
  public function createInstance($plugin_id, array $configuration = []): object {
    $worker = $this->inner->createInstance($plugin_id, $configuration);
    if (!$worker instanceof QueueWorkerInterface) {
      return $worker;
    }
    $definition = $worker->getPluginDefinition();
    $provider = is_array($definition) && is_string($definition['provider'] ?? NULL) ? $definition['provider'] : '';
    if ($this->gate->suspendsQueue((string) $plugin_id, $provider)) {
      return new SuspendedQueueWorker($worker, $this->activity, $this->environmentResolver->getEnvironment());
    }
    if ($plugin_id === GuardedMailgunQueueWorker::PLUGIN_ID) {
      return new GuardedMailgunQueueWorker($worker, $this->mailGuard);
    }
    return $worker;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefinition($plugin_id, $exception_on_invalid = TRUE): mixed {
    return $this->inner->getDefinition($plugin_id, $exception_on_invalid);
  }

  /**
   * {@inheritdoc}
   */
  public function getDefinitions(): array {
    return $this->inner->getDefinitions();
  }

  /**
   * {@inheritdoc}
   */
  public function hasDefinition($plugin_id): bool {
    return $this->inner->hasDefinition($plugin_id);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $options
   *   The options.
   */
  public function getInstance(array $options): object|false {
    return $this->inner->getInstance($options);
  }

  /**
   * {@inheritdoc}
   */
  public function clearCachedDefinitions(): void {
    if ($this->inner instanceof CachedDiscoveryInterface) {
      $this->inner->clearCachedDefinitions();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function useCaches($use_caches = FALSE): void {
    if ($this->inner instanceof CachedDiscoveryInterface) {
      $this->inner->useCaches($use_caches);
    }
  }

}
