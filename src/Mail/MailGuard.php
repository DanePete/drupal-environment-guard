<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Mail;

use Drupal\Component\Utility\Html;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\MailPolicy;
use Drupal\environment_guard\Policy\Policy;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Applies the mail policy to messages.
 *
 * Two entry points cover the ways Drupal sends mail:
 * - alterMessage(), from hook_mail_alter() running last, covers core's mail
 *   manager and everything that keeps it: mailsystem (which only picks the
 *   sender afterwards), symfony_mailer_lite, symfony_mailer's legacy path and
 *   any MailInterface plugin. Guarding here, before a sender is chosen, is
 *   why a per-module mailsystem entry cannot slip past the policy.
 * - onMessage(), from Symfony Mailer's MessageEvent, covers transports built
 *   with Drupal's event dispatcher, such as symfony_mailer 2.x.
 * Both re-evaluate every message, so recipients added between the two are
 * still checked, and neither trusts the marker header, which any module can
 * set. Decisions are idempotent because reroute addresses always count as
 * allowed; the marker only stops a second subject prefix.
 *
 * Every recipient-bearing value is read: $message['to'] and each To, Cc and
 * Bcc header in any letter case, as a string or a list, and the Resent-To,
 * Resent-Cc and Resent-Bcc headers too. Once a message is changed, all of
 * them are replaced by one canonical value each, so a duplicate header that
 * a sender folds or iterates cannot carry a recipient past the guard.
 */
final class MailGuard {

  /**
   * The header that marks a message the guard changed.
   */
  public const HEADER = 'X-Environment-Guard';

  /**
   * The header that records the original Bcc list.
   */
  private const BCC_RECORD = self::HEADER . '-Original-Bcc';

  /**
   * Recipient headers of a core message, lower case, and what each adds to.
   *
   * PHP's mail() pipes the message to "sendmail -t", which reads the
   * recipients from the header lines. When a message has any Resent- header
   * line, Exim, Postfix and Sendmail take the recipients from Resent-To,
   * Resent-Cc and Resent-Bcc instead of To, Cc and Bcc, so those count as
   * recipients too.
   */
  private const RECIPIENT_HEADERS = [
    'to' => 'to',
    'cc' => 'cc',
    'bcc' => 'bcc',
    'resent-to' => 'to',
    'resent-cc' => 'cc',
    'resent-bcc' => 'bcc',
  ];

  /**
   * Headers in which reroute_email records the original recipients.
   */
  private const REROUTE_EMAIL_ORIGINALS = [
    'to' => 'x-rerouted-original-to',
    'cc' => 'x-rerouted-original-cc',
    'bcc' => 'x-rerouted-original-bcc',
  ];

  /**
   * Constructs a MailGuard.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ActivityRecorder $activity,
  ) {}

  /**
   * Decides what to do with a set of recipients. Pure.
   *
   * @param \Drupal\environment_guard\Policy\MailPolicy $policy
   *   The mail policy.
   * @param list<string> $to
   *   To entries.
   * @param list<string> $cc
   *   Cc entries.
   * @param list<string> $bcc
   *   Bcc entries.
   * @param bool $parsed
   *   FALSE when a recipient-bearing value could not be read at all (a
   *   number or an object where addresses belong). Like an entry that is
   *   not a valid address, it blocks the message in block mode: what the
   *   guard cannot read, a sender may still deliver to. In reroute mode the
   *   message goes to the reroute addresses only.
   */
  public static function decide(MailPolicy $policy, array $to, array $cc = [], array $bcc = [], bool $parsed = TRUE): MailDecision {
    $mode = $policy->effectiveMode();
    if ($mode === MailMode::Allow) {
      return new MailDecision(MailDecision::UNCHANGED, $to, $cc, $bcc);
    }
    $all = array_merge($to, $cc, $bcc);
    $invalid = count(array_filter($all, static fn (string $entry): bool => AddressList::address($entry) === NULL));
    $keep = static function (array $entries) use ($policy): array {
      return array_values(array_filter($entries, static function (string $entry) use ($policy): bool {
        $address = AddressList::address($entry);
        return $address !== NULL && $policy->allowedRecipients->matches($address);
      }));
    };
    $allowed_to = $keep($to);
    $allowed_cc = $keep($cc);
    $allowed_bcc = $keep($bcc);
    $removed = count($all) - count($allowed_to) - count($allowed_cc) - count($allowed_bcc) + ($parsed ? 0 : 1);
    if ($removed === 0) {
      return new MailDecision(MailDecision::UNCHANGED, $to, $cc, $bcc);
    }

    if ($mode === MailMode::Reroute) {
      $new_to = $allowed_to;
      $seen = [];
      foreach ($new_to as $entry) {
        $seen[strtolower((string) AddressList::address($entry))] = TRUE;
      }
      foreach ($policy->rerouteTo as $address) {
        if (!isset($seen[strtolower($address)])) {
          $seen[strtolower($address)] = TRUE;
          $new_to[] = $address;
        }
      }
      return new MailDecision(MailDecision::REROUTED, $new_to, $allowed_cc, $allowed_bcc, $removed);
    }

    // Block: send to the allowed recipients only, or not at all. Without an
    // allowed To there is nobody to address it to, and moving a Bcc into To
    // would expose that recipient. A value the guard cannot parse blocks the
    // whole message.
    if ($allowed_to && $invalid === 0 && $parsed) {
      return new MailDecision(MailDecision::TRIMMED, $allowed_to, $allowed_cc, $allowed_bcc, $removed);
    }
    return new MailDecision(MailDecision::BLOCKED, [], [], [], $removed);
  }

  /**
   * Applies the policy to a core mail message array.
   *
   * Messages with send = FALSE are rewritten as well (without being counted
   * in the activity log): a module that defers sending, holds on to the
   * message and sends it later must find it already guarded. A blocked
   * message keeps no recipient at all, for the same reason.
   *
   * @param array<string, mixed> $message
   *   The message, as passed to hook_mail_alter().
   * @param bool $html_subject
   *   Whether the subject is still HTML, as it is before core's mail manager
   *   converts it to plain text. The prefix is then escaped to survive that
   *   conversion unchanged.
   */
  public function alterMessage(array &$message, bool $html_subject = TRUE): void {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL || $policy->mail->mode === MailMode::Allow) {
      return;
    }
    $headers = is_array($message['headers'] ?? NULL) ? $message['headers'] : [];
    $parsed = TRUE;
    $found = ['to' => self::entries($message['to'] ?? NULL, $parsed), 'cc' => [], 'bcc' => []];
    $raw = ['to' => [self::rawValue($message['to'] ?? NULL)], 'cc' => [], 'bcc' => []];
    $kept = [];
    foreach ($headers as $name => $value) {
      // A key with stray spaces or punctuation ("Cc:", " bcc ") still names
      // a recipient header: core's php_mail writes "Cc:" as "Cc:: x", which
      // a mail server may read as a Cc. As a recipient header it is left
      // out of a changed message, which gets one canonical key instead.
      $lower = strtolower(trim((string) $name, " \t\n\r\0\x0B:;,."));
      if (isset(self::RECIPIENT_HEADERS[$lower])) {
        $field = self::RECIPIENT_HEADERS[$lower];
        $found[$field] = array_merge($found[$field], self::entries($value, $parsed));
        $raw[$field][] = self::rawValue($value);
        continue;
      }
      // A changed message goes to its To, Cc and Bcc only. Any Resent- line
      // left on it, even Resent-From, would make the mail server look for
      // Resent- recipients instead.
      if (!str_starts_with($lower, 'resent-')) {
        $kept[$name] = $value;
      }
    }

    $decision = self::decide($policy->mail, $found['to'], $found['cc'], $found['bcc'], $parsed);
    if ($this->headerKey($headers, strtolower(self::BCC_RECORD)) !== NULL && !self::onlyRerouteTargets($decision->recipients(), $policy)) {
      $kept = self::withoutHeaders($kept, [self::BCC_RECORD]);
      $message['headers'] = self::withoutHeaders($headers, [self::BCC_RECORD]);
    }
    if ($decision->action === MailDecision::UNCHANGED) {
      return;
    }
    $sending = !empty($message['send']);
    $marked = $this->headerValue($headers, self::HEADER) !== NULL;
    $kept = self::withoutHeaders($kept, [self::HEADER, self::HEADER . '-Environment']);

    if ($decision->action === MailDecision::BLOCKED) {
      $message['send'] = FALSE;
      $message['to'] = '';
      $kept[self::HEADER] = MailDecision::BLOCKED;
      $message['headers'] = $kept;
      if ($sending) {
        $this->recordDecision($decision, $this->mailId($message), $policy);
      }
      return;
    }

    $join = static fn (array $values): string => implode(', ', array_filter($values, static fn (string $value): bool => $value !== ''));
    $originals = $this->originals($headers, $join($raw['to']), $join($raw['cc']), $join($raw['bcc']));
    $message['to'] = implode(', ', $decision->to);
    if ($decision->cc) {
      $kept['Cc'] = implode(', ', $decision->cc);
    }
    if ($decision->bcc) {
      $kept['Bcc'] = implode(', ', $decision->bcc);
    }
    foreach ($this->markHeaders($decision, $policy, $originals, !$marked) as $name => $value) {
      $kept[$name] = $value;
    }
    $message['headers'] = $kept;
    if ($decision->action === MailDecision::REROUTED && $policy->mail->subjectPrefix !== '' && !$marked) {
      $prefix = $html_subject ? Html::escape($policy->mail->subjectPrefix) : $policy->mail->subjectPrefix;
      $message['subject'] = $prefix . self::rawValue($message['subject'] ?? NULL);
    }
    if ($sending) {
      $this->recordDecision($decision, $this->mailId($message), $policy);
    }
  }

  /**
   * Applies the policy to a message already built for a provider's API.
   *
   * For mail queued in a provider's own format and sent later without
   * hook_mail_alter(), such as the Mailgun module's send queue: "to", "cc"
   * and "bcc" are strings or lists, "subject" is plain text, and headers are
   * fields named with a prefix ("h:X-..." for Mailgun).
   *
   * @param array<string, mixed> $fields
   *   The message fields.
   * @param string $id
   *   The ID to record, such as the queue name.
   * @param string $header_prefix
   *   The prefix of header fields.
   *
   * @return bool
   *   FALSE when the message must not be sent.
   */
  public function guardProviderMessage(array &$fields, string $id, string $header_prefix = 'h:'): bool {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL || $policy->mail->mode === MailMode::Allow) {
      return TRUE;
    }
    $parsed = TRUE;
    $found = [];
    foreach (['to', 'cc', 'bcc'] as $field) {
      $found[$field] = self::entries($fields[$field] ?? NULL, $parsed);
    }
    $decision = self::decide($policy->mail, $found['to'], $found['cc'], $found['bcc'], $parsed);
    if ($decision->action === MailDecision::UNCHANGED) {
      return TRUE;
    }
    $this->recordDecision($decision, $id, $policy);
    if ($decision->action === MailDecision::BLOCKED) {
      return FALSE;
    }
    $marked = isset($fields[$header_prefix . self::HEADER]);
    $fields['to'] = implode(', ', $decision->to);
    foreach (['cc' => $decision->cc, 'bcc' => $decision->bcc] as $field => $entries) {
      unset($fields[$field]);
      if ($entries) {
        $fields[$field] = implode(', ', $entries);
      }
    }
    $fields[$header_prefix . self::HEADER] = $decision->action;
    $fields[$header_prefix . self::HEADER . '-Environment'] = self::headerSafe($policy->environment->name);
    if ($decision->action === MailDecision::REROUTED && $policy->mail->subjectPrefix !== '' && !$marked) {
      $fields['subject'] = $policy->mail->subjectPrefix . self::rawValue($fields['subject'] ?? NULL);
    }
    return TRUE;
  }

  /**
   * Applies the policy to a Symfony Mailer message about to be sent.
   */
  public function onMessage(MessageEvent $event): void {
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL || $policy->mail->mode === MailMode::Allow || $event->isRejected()) {
      return;
    }
    $message = $event->getMessage();
    $envelope = $event->getEnvelope();

    if (!$message instanceof Email) {
      // Without headers only the envelope can be judged.
      $decision = self::decide($policy->mail, self::addressStrings($envelope->getRecipients()));
      if ($decision->action === MailDecision::BLOCKED) {
        $event->reject();
      }
      elseif ($decision->action !== MailDecision::UNCHANGED) {
        $event->setEnvelope(new Envelope($envelope->getSender(), Address::createArray($decision->to)));
      }
      if ($decision->action !== MailDecision::UNCHANGED) {
        $this->recordDecision($decision, 'symfony_mailer', $policy);
      }
      return;
    }

    // The marker is not trusted: recipients may have been added after the
    // hook path stamped it. It only stops a second subject prefix.
    $marked = $message->getHeaders()->has(self::HEADER);
    $to = self::addressStrings($message->getTo());
    $cc = self::addressStrings($message->getCc());
    $bcc = self::addressStrings($message->getBcc());
    // A recipient that is only on the envelope is still a recipient.
    $listed = [];
    foreach (array_merge($message->getTo(), $message->getCc(), $message->getBcc()) as $address) {
      $listed[strtolower($address->getAddress())] = TRUE;
    }
    foreach ($envelope->getRecipients() as $address) {
      if (!isset($listed[strtolower($address->getAddress())])) {
        $bcc[] = $address->toString();
      }
    }

    $decision = self::decide($policy->mail, $to, $cc, $bcc);
    if (!self::onlyRerouteTargets($decision->recipients(), $policy)) {
      $message->getHeaders()->remove(self::BCC_RECORD);
    }
    if ($decision->action === MailDecision::UNCHANGED) {
      return;
    }
    $id = 'symfony_mailer';
    if ($decision->action === MailDecision::BLOCKED) {
      $event->reject();
      $this->recordDecision($decision, $id, $policy);
      return;
    }

    $originals = [
      'to' => implode(', ', $to),
      'cc' => implode(', ', $cc),
      'bcc' => implode(', ', $bcc),
    ];
    // The same Address objects go into the headers and the envelope: API
    // transports tell To from Cc and Bcc by identity (see GuardedEnvelope).
    $recipients = [];
    foreach (['To' => $decision->to, 'Cc' => $decision->cc, 'Bcc' => $decision->bcc] as $name => $entries) {
      $addresses = Address::createArray($entries);
      $recipients = array_merge($recipients, $addresses);
      // An empty list would still render as an empty header line.
      $message->getHeaders()->remove($name);
      if ($addresses) {
        $message->getHeaders()->addMailboxListHeader($name, $addresses);
      }
    }
    foreach ($this->markHeaders($decision, $policy, $originals, !$marked) as $name => $value) {
      $message->getHeaders()->remove($name);
      $message->getHeaders()->addTextHeader($name, $value);
    }
    if ($decision->action === MailDecision::REROUTED && $policy->mail->subjectPrefix !== '' && !$marked) {
      $message->subject($policy->mail->subjectPrefix . (string) $message->getSubject());
    }
    $event->setEnvelope(new GuardedEnvelope($envelope->getSender(), $recipients));
    $this->recordDecision($decision, $id, $policy);
  }

  /**
   * Headers that mark a changed message and keep the original recipients.
   *
   * @param \Drupal\environment_guard\Mail\MailDecision $decision
   *   The decision.
   * @param \Drupal\environment_guard\Policy\Policy $policy
   *   The policy.
   * @param array{to: mixed, cc: mixed, bcc: mixed} $originals
   *   The original recipient header values.
   * @param bool $with_originals
   *   Whether to record the originals. A message that already carries the
   *   marker keeps the record it has, which names the first recipients.
   *
   * @return array<string, string>
   *   Header values, safe from header injection.
   */
  private function markHeaders(MailDecision $decision, Policy $policy, array $originals, bool $with_originals = TRUE): array {
    $headers = [
      self::HEADER => $decision->action,
      self::HEADER . '-Environment' => self::headerSafe($policy->environment->name),
    ];
    if (!$with_originals) {
      return $headers;
    }
    $labels = ['to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc'];
    if (!self::onlyRerouteTargetsSee($decision, $policy)) {
      // An original recipient still sees the message; recording the Bcc list
      // in a header would show them who was copied in secret.
      unset($labels['bcc']);
    }
    foreach ($labels as $key => $label) {
      $value = self::headerSafe(is_scalar($originals[$key]) ? (string) $originals[$key] : '');
      if ($value !== '') {
        $headers[self::HEADER . '-Original-' . $label] = $value;
      }
    }
    return $headers;
  }

  /**
   * Whether everyone who can see the headers is a reroute address.
   */
  private static function onlyRerouteTargetsSee(MailDecision $decision, Policy $policy): bool {
    return $decision->action === MailDecision::REROUTED && self::onlyRerouteTargets($decision->recipients(), $policy);
  }

  /**
   * Whether mail is rerouted and every entry is a reroute address.
   *
   * A record of the Bcc list is kept only while this holds. A message that
   * carries one from an earlier pass loses it once anyone else would see it,
   * such as an allowed address copied in after the first pass.
   *
   * @param list<string> $entries
   *   Recipient entries.
   * @param \Drupal\environment_guard\Policy\Policy $policy
   *   The policy.
   */
  private static function onlyRerouteTargets(array $entries, Policy $policy): bool {
    if ($policy->mail->effectiveMode() !== MailMode::Reroute) {
      return FALSE;
    }
    $targets = array_flip(array_map('strtolower', $policy->mail->rerouteTo));
    foreach ($entries as $entry) {
      if (!isset($targets[strtolower((string) AddressList::address($entry))])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The original recipients, preferring reroute_email's record when present.
   *
   * @param array<string, mixed> $headers
   *   The message headers.
   * @param mixed $to
   *   The current To.
   * @param mixed $cc
   *   The current Cc.
   * @param mixed $bcc
   *   The current Bcc.
   *
   * @return array{to: mixed, cc: mixed, bcc: mixed}
   *   The originals.
   */
  private function originals(array $headers, mixed $to, mixed $cc, mixed $bcc): array {
    $originals = ['to' => $to, 'cc' => $cc, 'bcc' => $bcc];
    if ($this->headerValue($headers, self::REROUTE_EMAIL_ORIGINALS['to']) !== NULL) {
      foreach (self::REROUTE_EMAIL_ORIGINALS as $key => $name) {
        $originals[$key] = $this->headerValue($headers, $name) ?? '';
      }
    }
    return $originals;
  }

  /**
   * Records the decision for the report and the log.
   */
  private function recordDecision(MailDecision $decision, string $id, Policy $policy): void {
    [$category, $message] = match ($decision->action) {
      MailDecision::REROUTED => [
        ActivityRecorder::MAIL_REROUTED,
        'Rerouted email @item on the @environment environment (@removed recipients replaced).',
      ],
      MailDecision::TRIMMED => [
        ActivityRecorder::MAIL_TRIMMED,
        'Removed @removed recipients from email @item on the @environment environment.',
      ],
      default => [
        ActivityRecorder::MAIL_BLOCKED,
        'Blocked email @item on the @environment environment (@removed recipients).',
      ],
    };
    $this->activity->record($category, $id, $policy->environment, $message, ['@removed' => $decision->removed]);
  }

  /**
   * A message's ID for logs: "module:key", never an address.
   *
   * @param array<string, mixed> $message
   *   The message.
   */
  private function mailId(array $message): string {
    $module = is_string($message['module'] ?? NULL) ? $message['module'] : 'unknown';
    $key = is_string($message['key'] ?? NULL) ? $message['key'] : '';
    return $module . ':' . $key;
  }

  /**
   * Finds a header's key, case-insensitively.
   *
   * @param array<string, mixed> $headers
   *   The headers.
   * @param string $name
   *   The header name, lower case.
   */
  private function headerKey(array $headers, string $name): ?string {
    foreach ($headers as $key => $value) {
      if (strtolower((string) $key) === $name && is_scalar($value) && trim((string) $value) !== '') {
        return (string) $key;
      }
    }
    return NULL;
  }

  /**
   * Reads a header's value, case-insensitively.
   *
   * @param array<string, mixed> $headers
   *   The headers.
   * @param string $name
   *   The header name.
   */
  private function headerValue(array $headers, string $name): ?string {
    $key = $this->headerKey($headers, strtolower($name));
    return $key === NULL ? NULL : (string) $headers[$key];
  }

  /**
   * Splits one recipient-bearing value into entries.
   *
   * @param mixed $value
   *   A string, a list of strings, or anything else a module put there.
   * @param bool $parsed
   *   Set to FALSE when the value cannot be read as addresses.
   *
   * @return list<string>
   *   The entries.
   */
  private static function entries(mixed $value, bool &$parsed): array {
    if ($value === NULL || $value === '') {
      return [];
    }
    if (is_string($value) || $value instanceof \Stringable) {
      return AddressList::split((string) $value);
    }
    if (!is_array($value)) {
      $parsed = FALSE;
      return [];
    }
    $entries = [];
    foreach ($value as $item) {
      if ($item === NULL || $item === '') {
        continue;
      }
      if (is_string($item) || $item instanceof \Stringable) {
        $entries = array_merge($entries, AddressList::split((string) $item));
        continue;
      }
      $parsed = FALSE;
    }
    return $entries;
  }

  /**
   * A value as a string, for the record of original recipients.
   */
  private static function rawValue(mixed $value): string {
    if (is_string($value) || $value instanceof \Stringable) {
      return (string) $value;
    }
    if (is_array($value)) {
      return implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) || $item instanceof \Stringable ? (string) $item : '', $value));
    }
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Removes headers by name, case-insensitively.
   *
   * @param array<string, mixed> $headers
   *   The headers.
   * @param list<string> $names
   *   Header names.
   *
   * @return array<string, mixed>
   *   The remaining headers.
   */
  private static function withoutHeaders(array $headers, array $names): array {
    $names = array_flip(array_map('strtolower', $names));
    return array_filter($headers, static fn (string|int $name): bool => !isset($names[strtolower(trim((string) $name))]), ARRAY_FILTER_USE_KEY);
  }

  /**
   * Formats addresses as strings.
   *
   * @param array<\Symfony\Component\Mime\Address> $addresses
   *   The addresses.
   *
   * @return list<string>
   *   "Name <address>" or "address" strings.
   */
  private static function addressStrings(array $addresses): array {
    return array_values(array_map(static fn (Address $address): string => $address->toString(), $addresses));
  }

  /**
   * Removes line breaks and control characters from a header value.
   */
  private static function headerSafe(string $value): string {
    return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
  }

}
