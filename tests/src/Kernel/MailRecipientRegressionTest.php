<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\environment_guard\Mail\MailGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Regression tests for recipients that used to escape the mail guard.
 *
 * Each test started as a reproduction from the independent review, written
 * to pass while the gap was open; the assertions now state the fixed
 * behavior.
 */
#[CoversClass(MailGuard::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailRecipientRegressionTest extends EnvironmentGuardKernelTestBase {

  use AssertMailTrait;

  /**
   * A message as core's mail manager hands it to hook_mail_alter().
   *
   * @param array<string, mixed> $overrides
   *   Keys to replace.
   *
   * @return array<string, mixed>
   *   The message.
   */
  private function message(array $overrides = []): array {
    return $overrides + [
      'id' => 'acme_receipt',
      'module' => 'acme',
      'key' => 'receipt',
      'to' => 'ok@example.com',
      'from' => 'shop@example.test',
      'reply-to' => NULL,
      'langcode' => 'en',
      'params' => [],
      'send' => TRUE,
      'subject' => 'Receipt',
      'body' => ['Thanks'],
      'headers' => [
        'From' => 'shop@example.test',
        'Content-Type' => 'text/plain; charset=UTF-8; format=flowed; delsp=yes',
      ],
    ];
  }

  /**
   * Blocks mail except to example.com, the usual "only staff" policy.
   */
  private function blockExceptStaff(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
  }

  /**
   * Every recipient-bearing header value, keyed by lower-case header name.
   *
   * @param array<string, mixed> $message
   *   The message.
   *
   * @return array<string, list<string>>
   *   Values as strings.
   */
  private function recipientHeaders(array $message): array {
    $found = [];
    foreach ($message['headers'] as $name => $value) {
      $lower = strtolower((string) $name);
      if (in_array($lower, ['to', 'cc', 'bcc'], TRUE)) {
        $found[$lower][] = is_array($value) ? implode(', ', $value) : (string) $value;
      }
    }
    return $found;
  }

  /**
   * A deferred message (send = FALSE, sent later) reaches nobody it blocks.
   *
   * This is the queue_mail pattern: a hook_mail_alter() stores the message
   * and sets send to FALSE; a queue worker later calls the Mail plugin's
   * format() and mail() directly, without hook_mail_alter().
   */
  public function testDeferredSendIsGuarded(): void {
    $this->blockExceptStaff();
    $message = $this->message(['to' => 'customer@example.net', 'send' => FALSE]);
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertSame('', $message['to'], 'The guard emptied the deferred, blocked message.');

    // A deferring module's worker, later, on this same copy.
    $plugin = $this->container->get('plugin.manager.mail')->getInstance(['module' => 'acme', 'key' => 'receipt']);
    $message['send'] = TRUE;
    $plugin->mail($plugin->format($message));
    $this->assertSame([], $this->getMails(['to' => 'customer@example.net']), 'Nothing reached the customer.');

    // queue_mail's worker on the copy it stored before the guard saw it:
    // its send alter hook runs first, and a blocked message is not sent.
    $stored = $this->message(['to' => 'customer@example.net']);
    $this->container->get('module_handler')->alter('queue_mail_send', $stored);
    $this->assertFalse($stored['send'], 'The worker does not send it.');
    $this->assertSame('', $stored['to']);
    $this->assertSame([['item' => 'acme:receipt', 'count' => 1]], array_map(
      static fn (array $row): array => ['item' => $row['item'], 'count' => $row['count']],
      $this->activity()['mail_blocked'] ?? [],
    ), 'Only the send was counted, not the deferral.');
  }

  /**
   * Every Bcc header is filtered, whatever its letter case.
   */
  public function testEveryBccKeyIsFiltered(): void {
    $this->blockExceptStaff();
    $message = $this->message();
    $message['headers']['Bcc'] = 'audit@example.net';
    $message['headers']['BCC'] = 'hidden@example.net';
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertArrayNotHasKey('bcc', $this->recipientHeaders($message), 'No Bcc header survived.');
    $this->assertSame('trimmed', $message['headers'][MailGuard::HEADER]);
    $this->assertSame('ok@example.com', $message['to']);
    $this->assertTrue($message['send']);
  }

  /**
   * An array-valued Cc header is parsed, not skipped.
   */
  public function testArrayCcIsFiltered(): void {
    $this->blockExceptStaff();
    $message = $this->message();
    $message['headers']['Cc'] = ['hidden@example.net', 'staff@example.com'];
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertSame(['cc' => ['staff@example.com']], $this->recipientHeaders($message));
  }

  /**
   * A To header (as opposed to $message['to']) is filtered as well.
   *
   * Core's php_mail plugin turns every header into a header line, and PHP's
   * mail() hands the message to "sendmail -t", which reads recipients from
   * the headers.
   */
  public function testToHeaderIsFiltered(): void {
    $this->blockExceptStaff();
    $message = $this->message();
    $message['headers']['To'] = 'hidden@example.net';
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertArrayNotHasKey('to', $this->recipientHeaders($message));
    $this->assertSame('ok@example.com', $message['to']);
  }

  /**
   * A marker header set by someone else does not exempt a message.
   */
  public function testMarkerHeaderIsNotTrustedByHookGuard(): void {
    $this->blockExceptStaff();
    $message = $this->message(['to' => 'customer@example.net']);
    $message['headers'][MailGuard::HEADER] = 'x';
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertFalse($message['send']);
    $this->assertStringNotContainsString('customer@example.net', (string) $message['to']);
  }

  /**
   * A recorded Bcc list is dropped once anyone else receives the message.
   *
   * The same rule as at the transport, for a message that reaches the hook
   * already guarded: an allowed staff address copied in after the first
   * pass must not see who was copied in secret.
   */
  public function testBccRecordIsDroppedForOtherRecipients(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@example.com']],
    ]);
    $guard = $this->container->get('environment_guard.mail_guard');
    $message = $this->message(['to' => 'customer@example.net']);
    $message['headers']['Bcc'] = 'audit@example.net';
    $guard->alterMessage($message);
    $this->assertSame('qa@example.test', $message['to']);
    $this->assertSame('audit@example.net', $message['headers']['X-Environment-Guard-Original-Bcc'], 'Only the reroute address sees the record.');

    // Unchanged otherwise: everyone is allowed.
    $message['headers']['cc'] = 'archive@example.com';
    $guard->alterMessage($message);
    $this->assertSame('qa@example.test', $message['to']);
    $this->assertSame('archive@example.com', $message['headers']['cc']);
    $this->assertArrayNotHasKey('X-Environment-Guard-Original-Bcc', $message['headers'], 'The archive address does not see the Bcc list.');
    $this->assertSame('customer@example.net', $message['headers']['X-Environment-Guard-Original-To']);

    // Changed again: a new customer is rerouted, and the record stays gone.
    $message['headers']['Bcc'] = 'second@example.net';
    $message['headers'][MailGuard::HEADER . '-Original-Bcc'] = 'audit@example.net';
    $guard->alterMessage($message);
    $this->assertSame('rerouted', $message['headers'][MailGuard::HEADER]);
    $this->assertSame('archive@example.com', $message['headers']['Cc']);
    $this->assertArrayNotHasKey('X-Environment-Guard-Original-Bcc', $message['headers']);
  }

  /**
   * Recipients added after the hook are still checked at the transport.
   *
   * The hook path stamps the marker header; a policy or adjuster can add
   * recipients before the message reaches a Symfony transport.
   */
  public function testMarkerHeaderIsNotTrustedByMessageEventGuard(): void {
    $this->blockExceptStaff();
    $email = (new Email())
      ->from('shop@example.test')
      ->to('ok@example.com')
      ->bcc('customer@example.net')
      ->subject('Receipt')
      ->text('Thanks');
    $email->getHeaders()->addTextHeader(MailGuard::HEADER, 'trimmed');
    $transport = new NullTransport($this->container->get('event_dispatcher'));
    $sent = $transport->send($email);
    $this->assertInstanceOf(SentMessage::class, $sent);
    $recipients = array_map(static fn (Address $a): string => $a->getAddress(), $sent->getEnvelope()->getRecipients());
    $this->assertSame(['ok@example.com'], array_values($recipients), 'The disallowed Bcc was removed from the envelope.');

    // The same message without the stamp is trimmed the same way.
    $email2 = (new Email())->from('shop@example.test')->to('ok@example.com')->bcc('customer@example.net')->subject('R')->text('T');
    $sent2 = $transport->send($email2, Envelope::create($email2));
    $this->assertInstanceOf(SentMessage::class, $sent2);
    $recipients2 = array_map(static fn (Address $a): string => $a->getAddress(), $sent2->getEnvelope()->getRecipients());
    $this->assertNotContains('customer@example.net', $recipients2);
  }

}
