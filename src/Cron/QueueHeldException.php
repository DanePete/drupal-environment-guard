<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

/**
 * Stops a queue runner that has no "not now" of its own.
 *
 * Core's queue API has SuspendQueueException; Advanced Queue's processor has
 * nothing a listener can use to skip a job, so the guard releases the job
 * and throws this to end the run.
 */
final class QueueHeldException extends \RuntimeException {

}
