<?php

declare(strict_types=1);

namespace Drupal\environment_guard\EventSubscriber;

use Drupal\environment_guard\Mail\MailGuard;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;

/**
 * Guards mail sent through Symfony Mailer transports.
 *
 * Fires for transports created with Drupal's event dispatcher (symfony_mailer
 * 2.x, symfony_mailer_lite). Core's own symfony_mailer plugin deliberately
 * builds its transport without the dispatcher; that mail is guarded in
 * hook_mail_alter() instead.
 */
final class MailerMessageSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a MailerMessageSubscriber.
   *
   * @param \Drupal\environment_guard\Mail\MailGuard $mailGuard
   *   The mail guard.
   */
  public function __construct(
    protected MailGuard $mailGuard,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run after other subscribers have finished addressing the message.
    return [MessageEvent::class => ['onMessage', -1000]];
  }

  /**
   * Applies the mail policy.
   */
  public function onMessage(MessageEvent $event): void {
    $this->mailGuard->onMessage($event);
  }

}
