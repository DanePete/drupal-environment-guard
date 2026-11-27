<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Policy\HttpMode;
use Drupal\environment_guard\Policy\HttpPolicy;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\PaymentMode;
use Drupal\environment_guard\Policy\PolicyResolver;
use Drupal\environment_guard\Policy\WebhookPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests building policies from configuration rows.
 */
#[CoversClass(PolicyResolver::class)]
#[CoversClass(HttpPolicy::class)]
#[CoversClass(WebhookPolicy::class)]
#[Group('environment_guard')]
final class PolicyTest extends UnitTestCase {

  /**
   * A well-formed row maps one to one.
   */
  public function testFromArray(): void {
    $environment = new Environment('dev', EnvironmentType::Development, 'settings');
    $policy = PolicyResolver::fromArray($environment, [
      'mail' => [
        'mode' => 'reroute',
        'reroute_to' => ['qa@example.test', ' ', 'qa@example.test'],
        'allowed_recipients' => ['*@acme.example'],
        'subject_prefix' => "[dev]\r\n ",
      ],
      'http' => ['mode' => 'allowlist', 'allowed_hosts' => ['api.example.com'], 'denied_hosts' => ['erp.example.com']],
      'cron' => ['disabled_modules' => ['acme_sync'], 'disabled_queues' => ['acme_*']],
      'payment' => ['mode' => 'disable', 'disable_live_credentials' => FALSE],
      'webhooks' => ['refused_routes' => ['commerce_payment.notify'], 'status_code' => 202],
    ]);
    $this->assertSame(MailMode::Reroute, $policy->mail->mode);
    $this->assertSame(['qa@example.test'], $policy->mail->rerouteTo, 'Blank and duplicate entries are dropped.');
    $this->assertSame('[dev] ', $policy->mail->subjectPrefix, 'Line breaks cannot reach a header.');
    $this->assertSame(HttpMode::Allowlist, $policy->http->mode);
    $this->assertTrue($policy->http->allows('api.example.com'));
    $this->assertFalse($policy->http->allows('other.example.com'));
    $this->assertTrue($policy->cron->disabledQueues->matches('acme_orders'));
    $this->assertSame(PaymentMode::Disable, $policy->payment->mode);
    $this->assertFalse($policy->payment->disableLiveCredentials);
    $this->assertSame(202, $policy->webhooks->effectiveStatusCode());
    $this->assertFalse($policy->lockdown);
  }

  /**
   * Garbage falls back to the protective default, never to "allow".
   */
  public function testInvalidValuesProtect(): void {
    $environment = new Environment('dev', EnvironmentType::Development, 'settings');
    $policy = PolicyResolver::fromArray($environment, [
      'mail' => ['mode' => 'yes please', 'reroute_to' => 'qa@example.test'],
      'http' => ['mode' => NULL],
      'cron' => 'everything',
      'payment' => ['mode' => 'live'],
      'webhooks' => ['status_code' => 999],
    ]);
    $this->assertSame(MailMode::Block, $policy->mail->mode);
    $this->assertSame([], $policy->mail->rerouteTo);
    $this->assertSame(HttpMode::Denylist, $policy->http->mode);
    $this->assertTrue($policy->cron->isEmpty());
    $this->assertSame(PaymentMode::Test, $policy->payment->mode);
    $this->assertTrue($policy->payment->disableLiveCredentials);
    $this->assertSame(403, $policy->webhooks->effectiveStatusCode());

    $empty = PolicyResolver::fromArray($environment, []);
    $this->assertSame(MailMode::Block, $empty->mail->mode);
  }

  /**
   * Denied hosts are refused in both filtering modes.
   */
  public function testDenyAlwaysWins(): void {
    $allowlist = new HttpPolicy(HttpMode::Allowlist, ['*'], ['erp.example.com']);
    $this->assertFalse($allowlist->allows('erp.example.com'));
    $this->assertTrue($allowlist->allows('api.example.com'));
    $denylist = new HttpPolicy(HttpMode::Denylist, [], ['erp.example.com']);
    $this->assertFalse($denylist->allows('ERP.example.com.'));
    $this->assertTrue($denylist->allows('api.example.com'));
    $this->assertTrue((new HttpPolicy(HttpMode::Allow, [], ['*']))->allows('erp.example.com'));
  }

}
