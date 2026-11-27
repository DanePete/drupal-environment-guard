<?php

declare(strict_types=1);

namespace Drupal\environment_guard\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Cron\QueueHeldException;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Holds Advanced Queue jobs the way core queues are held.
 *
 * Advanced Queue has its own job table and runners (its cron hook and
 * "drush advancedqueue:queue:process", often kept running by a process
 * supervisor), so suspending core queue workers does not reach it. It is
 * common on Commerce sites: commerce_recurring renews subscriptions and
 * retries payments through it. Its processor announces each job before
 * running it; a job in a held queue is released back to the queue at once
 * and the run is stopped, so nothing is processed and nothing is lost.
 *
 * A queue is held when its ID matches the policy's suspended queues, in
 * lockdown, and while a database copy is unacknowledged. Event names and
 * methods are used by name, so this class loads without Advanced Queue.
 */
final class AdvancedQueueGuardSubscriber implements EventSubscriberInterface {

  /**
   * Advanced Queue's AdvancedQueueEvents::PRE_PROCESS.
   */
  public const PRE_PROCESS = 'advancedqueue.pre_process';

  /**
   * Constructs an AdvancedQueueGuardSubscriber.
   *
   * @param \Drupal\environment_guard\Cron\CronGate $gate
   *   The cron gate.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, to reach the job's queue backend.
   */
  public function __construct(
    protected CronGate $gate,
    protected ActivityRecorder $activity,
    protected EnvironmentResolverInterface $environmentResolver,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // First, before anything reacts to a job that will not run.
    return [self::PRE_PROCESS => ['onPreProcess', 1000]];
  }

  /**
   * Releases a held job and stops the run.
   *
   * @param object $event
   *   Advanced Queue's JobEvent.
   */
  public function onPreProcess(object $event): void {
    $job = method_exists($event, 'getJob') ? $event->getJob() : NULL;
    if (!is_object($job) || !method_exists($job, 'getQueueId')) {
      return;
    }
    $queue_id = (string) $job->getQueueId();
    if (!$this->gate->suspendsQueue($queue_id, 'advancedqueue')) {
      return;
    }
    $this->release($job, $queue_id);
    $environment = $this->environmentResolver->getEnvironment();
    $this->activity->record(
      ActivityRecorder::QUEUE_SUSPENDED,
      'advancedqueue:' . $queue_id,
      $environment,
      'Held the Advanced Queue queue @item on the @environment environment.',
    );
    throw new QueueHeldException(sprintf('Environment Guard holds the Advanced Queue queue %s on the %s environment; the job was returned to the queue.', $queue_id, $environment->name));
  }

  /**
   * Puts a claimed job back, as Advanced Queue's own backends do.
   */
  private function release(object $job, string $queue_id): void {
    if (!method_exists($job, 'getId') || !$this->entityTypeManager->hasDefinition('advancedqueue_queue')) {
      return;
    }
    $queue = $this->entityTypeManager->getStorage('advancedqueue_queue')->load($queue_id);
    $backend = is_object($queue) && method_exists($queue, 'getBackend') ? $queue->getBackend() : NULL;
    if (is_object($backend) && method_exists($backend, 'releaseJob')) {
      $backend->releaseJob($job->getId());
    }
  }

}
