<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * The mail part of a policy.
 */
final class MailPolicy {

  /**
   * Recipients that are always delivered to.
   */
  public readonly PatternList $allowedRecipients;

  /**
   * Constructs a MailPolicy.
   *
   * @param \Drupal\environment_guard\Policy\MailMode $mode
   *   The mode.
   * @param list<string> $rerouteTo
   *   Addresses that receive rerouted mail.
   * @param list<string> $allowedRecipients
   *   Address patterns delivered to as addressed, such as "*@example.com".
   * @param string $subjectPrefix
   *   Text put before the subject of rerouted mail.
   */
  public function __construct(
    public readonly MailMode $mode,
    public readonly array $rerouteTo = [],
    array $allowedRecipients = [],
    public readonly string $subjectPrefix = '',
  ) {
    // While rerouting, the reroute targets are allowed by definition, so a
    // message that was already rerouted (by this module or another) is left
    // alone. In any other mode they are not: the form hides them but keeps
    // them stored, and addresses left over from an earlier setting must not
    // go on receiving mail once the site is set to block.
    $this->allowedRecipients = new PatternList($mode === MailMode::Reroute ? array_merge($allowedRecipients, $rerouteTo) : $allowedRecipients);
  }

  /**
   * Whether reroute was chosen without an address to reroute to.
   *
   * Mail is then blocked rather than silently dropped or sent as addressed,
   * and the status report says so.
   */
  public function isMisconfigured(): bool {
    return $this->mode === MailMode::Reroute && $this->rerouteTo === [];
  }

  /**
   * The mode that is actually applied.
   */
  public function effectiveMode(): MailMode {
    return $this->isMisconfigured() ? MailMode::Block : $this->mode;
  }

}
