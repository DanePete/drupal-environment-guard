<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Environment\Environment;

/**
 * Stands in for a queue worker the environment's policy suspends.
 *
 * Throwing SuspendQueueException is the queue API's own "not now": core's
 * cron runner and Drush's queue:run both release the claimed item and move
 * on, so nothing is lost and the queue resumes as soon as the policy allows
 * it. The item stays where it was; only its claim is undone.
 */
final class SuspendedQueueWorker implements QueueWorkerInterface {

  /**
   * Constructs a SuspendedQueueWorker.
   *
   * @param \Drupal\Core\Queue\QueueWorkerInterface $inner
   *   The real worker, used for its definition only.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment in force.
   */
  public function __construct(
    protected QueueWorkerInterface $inner,
    protected ActivityRecorder $activity,
    protected Environment $environment,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processItem($data): never {
    $this->activity->record(
      ActivityRecorder::QUEUE_SUSPENDED,
      $this->inner->getPluginId(),
      $this->environment,
      'Suspended the @item queue on the @environment environment.',
    );
    throw new SuspendQueueException(sprintf('Environment Guard suspends this queue on the %s environment.', $this->environment->name));
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginId(): string {
    return $this->inner->getPluginId();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>|object
   *   The definition.
   */
  public function getPluginDefinition() {
    return $this->inner->getPluginDefinition();
  }

}
