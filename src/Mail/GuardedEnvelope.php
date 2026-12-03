<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Mail;

use Symfony\Component\Mailer\Envelope;

/**
 * An envelope whose recipients are the message's own Address objects.
 *
 * Symfony's API transports (Mailgun, SendGrid, Postmark and others) send as
 * "to" every envelope recipient that is not one of the message's Cc or Bcc
 * Address objects, compared by identity. A plain Envelope copies the
 * addresses it is given, so a guarded message sent through one of those
 * transports would show every Cc and Bcc recipient in "to". This envelope
 * hands back the objects it was given, which are the ones in the headers.
 * Unlike the envelope Symfony derives from the headers, it does not follow
 * recipients that a later listener adds to them.
 */
final class GuardedEnvelope extends Envelope {

  /**
   * The recipients as given.
   *
   * @var list<\Symfony\Component\Mime\Address>
   */
  private array $given = [];

  /**
   * {@inheritdoc}
   *
   * @param array<\Symfony\Component\Mime\Address> $recipients
   *   The recipients.
   */
  public function setRecipients(array $recipients): void {
    // The parent validates them and keeps its own copies.
    parent::setRecipients($recipients);
    $this->given = array_values($recipients);
  }

  /**
   * {@inheritdoc}
   *
   * @return list<\Symfony\Component\Mime\Address>
   *   The recipients.
   */
  public function getRecipients(): array {
    return $this->given;
  }

}
