<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\environment_guard\Mail\MailGuard;

/**
 * Mail hook implementations.
 */
final class MailHooks {

  /**
   * Constructs a MailHooks object.
   *
   * @param \Drupal\environment_guard\Mail\MailGuard $mailGuard
   *   The mail guard.
   */
  public function __construct(
    protected MailGuard $mailGuard,
  ) {}

  /**
   * Implements hook_mail_alter().
   *
   * Runs last so it sees the recipients every other module settled on,
   * including Cc and Bcc headers added late and reroute_email's changes.
   *
   * @param array<string, mixed> $message
   *   The message.
   */
  #[Hook('mail_alter', order: Order::Last)]
  public function mailAlter(array &$message): void {
    $this->mailGuard->alterMessage($message);
  }

  /**
   * Implements hook_queue_mail_send_alter().
   *
   * The queue_mail module stores a message in its own hook_mail_alter(),
   * which on Drupal 11 runs before this module's even though this one asks
   * to run last, and its queue worker later calls the Mail plugin directly.
   * This hook is the last thing its worker runs before sending, so the
   * policy of the environment that sends the message applies, including to
   * messages queued on production before the database was copied.
   *
   * @param array<string, mixed> $message
   *   The queued message.
   */
  #[Hook('queue_mail_send_alter')]
  public function queueMailSendAlter(array &$message): void {
    $this->mailGuard->alterMessage($message);
  }

}
