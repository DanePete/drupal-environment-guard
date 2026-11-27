<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Hook\MailHooks;
use Drupal\environment_guard\Mail\MailGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests mail sent through core's mail manager.
 */
#[CoversClass(MailGuard::class)]
#[CoversClass(MailHooks::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class MailGuardTest extends EnvironmentGuardKernelTestBase {

  use AssertMailTrait;

  /**
   * Sends the test module's message.
   *
   * @param string $to
   *   The To value.
   * @param array<string, mixed> $params
   *   Message parameters.
   *
   * @return array<string, mixed>
   *   The message as the mail manager returns it.
   */
  private function send(string $to, array $params = []): array {
    return $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', $to, 'en', $params);
  }

  /**
   * Reroutes to the listed addresses and records who it was for.
   */
  public function testReroute(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'subject_prefix' => '[dev] '],
    ]);
    $result = $this->send('Jane Doe <jane@example.net>', ['cc' => 'boss@example.net', 'bcc' => 'audit@example.net']);
    $this->assertTrue($result['result']);

    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $mail = $mails[0];
    $this->assertSame('qa@example.test', $mail['to']);
    $this->assertSame('[dev] Your order at Acme', $mail['subject']);
    $this->assertArrayNotHasKey('Cc', $mail['headers']);
    $this->assertArrayNotHasKey('Bcc', $mail['headers']);
    $this->assertSame('rerouted', $mail['headers']['X-Environment-Guard']);
    $this->assertSame('dev', $mail['headers']['X-Environment-Guard-Environment']);
    $this->assertSame('Jane Doe <jane@example.net>', $mail['headers']['X-Environment-Guard-Original-To']);
    $this->assertSame('boss@example.net', $mail['headers']['X-Environment-Guard-Original-Cc']);
    $this->assertSame('audit@example.net', $mail['headers']['X-Environment-Guard-Original-Bcc']);

    $activity = $this->activity();
    $this->assertSame('environment_guard_test:order', $activity[ActivityRecorder::MAIL_REROUTED][0]['item']);
    $this->assertSame(1, $activity[ActivityRecorder::MAIL_REROUTED][0]['count']);
  }

  /**
   * Bcc recipients are never revealed to someone who still gets the mail.
   */
  public function testBccNotRevealedToOriginalRecipients(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test'], 'allowed_recipients' => ['*@acme.example']],
    ]);
    $this->send('staff@acme.example, jane@example.net', ['bcc' => 'auditor@example.net']);
    $mail = $this->getMails()[0];
    $this->assertSame('staff@acme.example, qa@example.test', $mail['to']);
    $this->assertSame('staff@acme.example, jane@example.net', $mail['headers']['X-Environment-Guard-Original-To']);
    $this->assertArrayNotHasKey('X-Environment-Guard-Original-Bcc', $mail['headers']);

    $this->container->get('state')->delete('system.test_mail_collector');
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@acme.example']]]);
    $this->send('staff@acme.example', ['bcc' => 'auditor@example.net']);
    $mail = $this->getMails()[0];
    $this->assertSame('trimmed', $mail['headers']['X-Environment-Guard']);
    $this->assertArrayNotHasKey('X-Environment-Guard-Original-Bcc', $mail['headers']);
  }

  /**
   * Blocks and says so in the result, without an error.
   */
  public function testBlock(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $result = $this->send('jane@example.net');
    $this->assertNull($result['result'], 'A cancelled message reports NULL, not failure.');
    $this->assertSame([], $this->getMails());
    $this->assertSame(1, $this->activity()[ActivityRecorder::MAIL_BLOCKED][0]['count']);
  }

  /**
   * Allowed recipients still receive mail; the rest are removed.
   */
  public function testAllowedRecipients(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@acme.example']]]);
    $this->send('staff@acme.example, customer@example.net', ['cc' => 'lead@acme.example, other@example.net']);
    $mail = $this->getMails()[0];
    $this->assertSame('staff@acme.example', $mail['to']);
    $this->assertSame('lead@acme.example', $mail['headers']['Cc']);
    $this->assertSame('trimmed', $mail['headers']['X-Environment-Guard']);
    $this->assertSame('staff@acme.example, customer@example.net', $mail['headers']['X-Environment-Guard-Original-To']);

    // Entirely allowed mail is not marked at all.
    $this->container->get('state')->delete('system.test_mail_collector');
    $this->send('staff@acme.example');
    $mail = $this->getMails()[0];
    $this->assertSame('staff@acme.example', $mail['to']);
    $this->assertArrayNotHasKey('X-Environment-Guard', $mail['headers']);
  }

  /**
   * A Bcc added by another module's alter hook is still caught.
   */
  public function testRunsAfterOtherAlterHooks(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->send('qa@example.test', ['late_bcc' => 'snoop@example.net']);
    $mail = $this->getMails()[0];
    $this->assertSame('qa@example.test', $mail['to']);
    $this->assertArrayNotHasKey('Bcc', $mail['headers']);
    $this->assertSame('snoop@example.net', $mail['headers']['X-Environment-Guard-Original-Bcc']);
  }

  /**
   * Reroute without an address blocks rather than dropping mail silently.
   */
  public function testRerouteWithoutAddressBlocks(): void {
    // Stored around validation, as a settings.php override could.
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['mail'] = [
      'mode' => 'reroute',
      'reroute_to' => [],
    ];
    $this->resetGuard();
    $result = $this->send('jane@example.net');
    unset($GLOBALS['config']['environment_guard.settings']);
    $this->assertNull($result['result']);
    $this->assertSame([], $this->getMails());
  }

  /**
   * A message reroute_email already rerouted keeps its original recipients.
   */
  public function testKeepsRerouteEmailOriginals(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    // What reroute_email leaves behind when its own target is not allowed.
    $message = [
      'module' => 'environment_guard_test',
      'key' => 'order',
      'to' => 'reroute-target@example.org',
      'send' => TRUE,
      'subject' => 'Your order at Acme',
      'headers' => [
        'X-Rerouted-Status' => 'REROUTED',
        'X-Rerouted-Original-to' => 'jane@example.net',
        'X-Rerouted-Original-cc' => 'boss@example.net',
      ],
    ];
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertSame('qa@example.test', $message['to']);
    $this->assertSame('jane@example.net', $message['headers']['X-Environment-Guard-Original-To']);
    $this->assertSame('boss@example.net', $message['headers']['X-Environment-Guard-Original-Cc']);
    $this->assertSame('REROUTED', $message['headers']['X-Rerouted-Status'], 'reroute_email\'s own record is kept.');
  }

  /**
   * Header values written by the guard cannot carry new headers.
   */
  public function testHeaderInjection(): void {
    $this->setGuardSettings(['environment' => "dev\r\nBcc: evil@example.org", 'type' => 'development']);
    $this->setPolicy('development', ['mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']]]);
    $this->send('jane@example.net');
    $mail = $this->getMails()[0];
    $this->assertSame('dev Bcc: evil@example.org', $mail['headers']['X-Environment-Guard-Environment']);
    $this->assertArrayNotHasKey('Bcc', $mail['headers']);
  }

  /**
   * Mail is untouched on production, byte for byte.
   */
  public function testProductionUntouched(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block']]);
    $this->setEnvironment('production', 'live');
    $result = $this->send('Jane <jane@example.net>', ['cc' => 'boss@example.net', 'bcc' => 'audit@example.net']);
    $this->assertTrue($result['result']);
    $mail = $this->getMails()[0];
    $this->assertSame('Jane <jane@example.net>', $mail['to']);
    $this->assertSame('boss@example.net', $mail['headers']['Cc']);
    $this->assertSame('audit@example.net', $mail['headers']['Bcc']);
    $this->assertSame([], preg_grep('/^X-Environment-Guard/', array_keys($mail['headers'])));
    $this->assertSame([], $this->activity());

    // The hook leaves the array exactly as it found it.
    $message = ['to' => 'jane@example.net', 'send' => TRUE, 'headers' => ['Cc' => 'a@example.net'], 'subject' => 'x'];
    $before = $message;
    $this->container->get('environment_guard.mail_guard')->alterMessage($message);
    $this->assertSame($before, $message);
  }

}
