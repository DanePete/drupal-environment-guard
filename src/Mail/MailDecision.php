<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Mail;

/**
 * What to do with one message.
 */
final class MailDecision {

  // The message goes out as addressed.
  public const UNCHANGED = 'unchanged';
  // Disallowed recipients were replaced by the reroute addresses.
  public const REROUTED = 'rerouted';
  // Disallowed recipients were removed; allowed ones still receive it.
  public const TRIMMED = 'trimmed';
  // The message is not sent.
  public const BLOCKED = 'blocked';

  /**
   * Constructs a MailDecision.
   *
   * @param string $action
   *   One of the class constants.
   * @param list<string> $to
   *   New To entries.
   * @param list<string> $cc
   *   New Cc entries.
   * @param list<string> $bcc
   *   New Bcc entries.
   * @param int $removed
   *   How many recipients were taken off.
   */
  public function __construct(
    public readonly string $action,
    public readonly array $to = [],
    public readonly array $cc = [],
    public readonly array $bcc = [],
    public readonly int $removed = 0,
  ) {}

  /**
   * Every recipient entry after the decision.
   *
   * @return list<string>
   *   To, Cc and Bcc entries.
   */
  public function recipients(): array {
    return array_merge($this->to, $this->cc, $this->bcc);
  }

}
