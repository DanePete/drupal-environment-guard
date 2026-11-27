<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cron;

use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\environment_guard\Mail\MailGuard;

/**
 * Applies the mail policy to the Mailgun module's send queue.
 *
 * Mailgun's Mail plugin can queue messages already converted to Mailgun's
 * API format; its worker sends them through the Mailgun SDK, without
 * hook_mail_alter() or a Symfony Mailer event. Messages queued on
 * production before the database was copied would go to real customers.
 * This wrapper applies the policy of the environment that sends the item.
 *
 * @see https://git.drupalcode.org/project/mailgun
 */
final class GuardedMailgunQueueWorker implements QueueWorkerInterface {

  /**
   * The queue worker plugin ID, and queue name, of Mailgun's send queue.
   */
  public const PLUGIN_ID = 'mailgun_send_mail';

  /**
   * Constructs a GuardedMailgunQueueWorker.
   *
   * @param \Drupal\Core\Queue\QueueWorkerInterface $inner
   *   Mailgun's worker.
   * @param \Drupal\environment_guard\Mail\MailGuard $mailGuard
   *   The mail guard.
   */
  public function __construct(
    protected QueueWorkerInterface $inner,
    protected MailGuard $mailGuard,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    // Mailgun queues a stdClass with one property, "message".
    $message = $data instanceof \stdClass ? ($data->message ?? NULL) : (is_array($data) ? ($data['message'] ?? NULL) : NULL);
    if (!is_array($message)) {
      // An item the guard cannot read could still be sent: keep it queued.
      throw new SuspendQueueException('Environment Guard cannot read this Mailgun queue item, so it is left in the queue.');
    }
    if (!$this->mailGuard->guardProviderMessage($message, self::PLUGIN_ID)) {
      // Blocked: done with the item, so the queue does not retry it.
      return;
    }
    if ($data instanceof \stdClass) {
      $data->message = $message;
    }
    else {
      $data['message'] = $message;
    }
    $this->inner->processItem($data);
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
