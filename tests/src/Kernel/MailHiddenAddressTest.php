<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\Mail\AddressList;
use Drupal\environment_guard\Mail\MailGuard;
use Drupal\environment_guard_test\Plugin\Mail\RecordingPhpMail;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests recipients that the guard and core's own sender read differently.
 *
 * The guard keeps commas inside quotes, comments and angle brackets
 * together. Core's php_mail and symfony_mailer plugins split the Cc and Bcc
 * headers at every comma that is not inside a quoted field, so an address
 * the guard took for part of a display name or a comment is a recipient of
 * its own to them. The messages here go through core's real php_mail code,
 * with only the final mail() call recorded instead of made.
 */
#[CoversClass(MailGuard::class)]
#[CoversClass(AddressList::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailHiddenAddressTest extends EnvironmentGuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('system.site')->set('mail', 'shop@example.test')->set('name', 'Acme')->save();
    $this->config('system.mail')->set('interface.environment_guard_test', 'environment_guard_test_php_mail')->save();
    // Core's php_mail reads the server software from the request.
    $this->container->get('request_stack')->getCurrentRequest()?->server->set('SERVER_SOFTWARE', 'Apache');
  }

  /**
   * Sends the test module's message through core's php_mail code.
   *
   * @param string $to
   *   The To value.
   * @param array<string, mixed> $params
   *   Optional 'cc' and 'bcc' header values, and 'headers' by name.
   *
   * @return list<string>
   *   What each mail() call was handed: the To value and the header lines.
   */
  private function send(string $to, array $params = []): array {
    $state = $this->container->get('state');
    $state->delete(RecordingPhpMail::STATE_KEY);
    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', $to, 'en', $params);
    $calls = $state->get(RecordingPhpMail::STATE_KEY, []);
    return array_values(array_map(static fn (array $call): string => $call['to'] . "\n" . $call['headers'], is_array($calls) ? $calls : []));
  }

  /**
   * A well-formed message to staff reaches core's sender as addressed.
   *
   * The control: it proves the messages in this class do reach mail().
   */
  public function testStaffMailIsSent(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $calls = $this->send('ok@example.com', ['cc' => '"Doe, Jane (Sales)" <jane@example.com>, "joe@example.com" <joe@example.com>']);
    $this->assertCount(1, $calls);
    $this->assertStringStartsWith("ok@example.com\n", $calls[0]);
    $this->assertStringContainsString('jane@example.com', $calls[0]);
    $this->assertStringContainsString('joe@example.com', $calls[0]);
  }

  /**
   * An address hidden beside an allowed one never reaches the sender.
   *
   * @param string $header
   *   The header that carries the value: "cc" or "bcc".
   * @param string $value
   *   A header value core splits into a staff address and a customer.
   */
  #[DataProvider('hiddenAddresses')]
  public function testHiddenAddressIsNotDelivered(string $header, string $value): void {
    // Block, except for staff.
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $calls = $this->send('ok@example.com', [$header => $value]);
    foreach ($calls as $call) {
      $this->assertStringNotContainsString('customer@example.net', $call, 'The customer is not on what mail() was handed.');
    }
    $this->assertSame([], $calls, 'A value that cannot be read as one recipient blocks the message.');
    $this->assertSame('environment_guard_test:order', $this->activity()['mail_blocked'][0]['item']);

    // Reroute, except for staff: the message goes to the reroute address.
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@example.com']],
    ]);
    $calls = $this->send('ok@example.com', [$header => $value]);
    $this->assertCount(1, $calls);
    $this->assertStringStartsWith("ok@example.com, qa@example.test\n", $calls[0]);
    $this->assertDoesNotMatchRegularExpression('/^(To|Cc|Bcc):/mi', $calls[0], 'No header line names a recipient; the unreadable one is gone.');
  }

  /**
   * Data for testHiddenAddressIsNotDelivered().
   *
   * @return array<string, array{string, string}>
   *   Header name and value.
   */
  public static function hiddenAddresses(): array {
    return [
      'unclosed quote after the address' => ['cc', 'Staff <staff@example.com> "x, customer@example.net'],
      'unclosed quote in the name' => ['cc', 'Jo "Staff <staff@example.com>, customer@example.net'],
      'unclosed comment after the address' => ['bcc', 'Staff <staff@example.com> (x, customer@example.net'],
      'unclosed comment in the name' => ['bcc', 'Team (EU <staff@example.com>, customer@example.net'],
    ];
  }

  /**
   * A Resent- recipient never reaches the sender.
   *
   * Core's php_mail hands the message to PHP's mail(), which pipes it to
   * "sendmail -t": the mail server reads the recipients from the header
   * lines. When a message has Resent- header lines, Exim, Postfix and
   * Sendmail deliver to Resent-To, Resent-Cc and Resent-Bcc instead of To,
   * Cc and Bcc, so a Resent-To left on a rerouted message is the only
   * recipient the server sees.
   *
   * @param string $header
   *   The Resent- header that names the customer.
   */
  #[DataProvider('resentHeaders')]
  public function testResentRecipientIsNotDelivered(string $header): void {
    $params = ['headers' => [$header => 'Jane <customer@example.net>', 'Resent-From' => 'shop@example.test']];

    // Block, except for staff: staff still get it, as a plain message.
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $calls = $this->send('ok@example.com', $params);
    $this->assertCount(1, $calls);
    $this->assertStringStartsWith("ok@example.com\n", $calls[0]);
    $this->assertDoesNotMatchRegularExpression('/^(Resent-[a-z]+|To|Cc|Bcc):/mi', $calls[0], 'No header line names a recipient, and no Resent- line is left to steer the mail server.');

    // Reroute: the message goes to the reroute address only.
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@example.com']],
    ]);
    $calls = $this->send('customer@example.net', $params);
    $this->assertCount(1, $calls);
    $this->assertStringStartsWith("qa@example.test\n", $calls[0]);
    $this->assertDoesNotMatchRegularExpression('/^(Resent-[a-z]+|To|Cc|Bcc):/mi', $calls[0], 'No header line names a recipient.');
    $this->assertSame('environment_guard_test:order', $this->activity()['mail_rerouted'][0]['item']);

    // A Resent- recipient the policy allows is left as addressed.
    $calls = $this->send('ok@example.com', ['headers' => [$header => 'staff@example.com']]);
    $this->assertCount(1, $calls);
    $this->assertMatchesRegularExpression('/^' . $header . ': staff@example\.com\r$/mi', $calls[0]);
  }

  /**
   * Data for testResentRecipientIsNotDelivered().
   *
   * @return array<string, array{string}>
   *   Header name.
   */
  public static function resentHeaders(): array {
    return [
      'Resent-To' => ['Resent-To'],
      'Resent-Cc' => ['Resent-Cc'],
      'Resent-Bcc, lower case' => ['resent-bcc'],
    ];
  }

  /**
   * A recipient header key with stray punctuation or spaces still counts.
   *
   * Core's php_mail writes a key such as "Cc:" as the line
   * "Cc:: customer@example.net", which a mail server reading the header
   * lines may still take as a Cc. A key with spaces makes core's sender
   * throw. Either way the guard reads it as the header it names, and a
   * message it changes keeps none of these keys.
   *
   * @param string $key
   *   The malformed header key.
   */
  #[DataProvider('malformedKeys')]
  public function testMalformedRecipientKeyCounts(string $key): void {
    // Block, except for staff: the customer is taken off.
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $calls = $this->send('ok@example.com', ['headers' => [$key => 'Jane <customer@example.net>']]);
    $this->assertCount(1, $calls);
    $this->assertStringStartsWith("ok@example.com\n", $calls[0]);
    $this->assertDoesNotMatchRegularExpression('/^(?!X-Environment-Guard-Original-).*customer@example\.net/m', $calls[0], 'Only the record of the originals names the customer.');

    // Reroute: an allowed address under a malformed key is written back
    // under the canonical one.
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@example.com']],
    ]);
    $calls = $this->send('customer@example.net', ['headers' => [$key => 'staff@example.com']]);
    $this->assertCount(1, $calls);
    $this->assertMatchesRegularExpression('/^(staff@example\.com, )?qa@example\.test\n/', $calls[0]);
    $this->assertMatchesRegularExpression('/^(staff@example\.com, qa@example\.test|(Cc|Bcc): staff@example\.com\r)$/m', $calls[0], 'Staff still receive it.');
    $this->assertDoesNotMatchRegularExpression('/^\S*:\S*:/m', $calls[0], 'No header line has a doubled colon.');
    $this->assertDoesNotMatchRegularExpression('/^\s/m', $calls[0], 'No header line starts with a space.');
  }

  /**
   * Data for testMalformedRecipientKeyCounts().
   *
   * @return array<string, array{string}>
   *   Header key.
   */
  public static function malformedKeys(): array {
    return [
      'colon' => ['Cc:'],
      'space and colon' => ['bcc :'],
      'spaces around' => [' Cc: '],
      'Resent- with a colon' => ['Resent-To:'],
    ];
  }

}
