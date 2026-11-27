<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\environment_guard\Drush\Commands\EnvironmentGuardCommands;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the check's exit code for live payment keys on a copy.
 *
 * The check is the deploy gate; a copy that holds a live key must fail it,
 * however the guard handles the gateway at runtime.
 */
#[CoversClass(EnvironmentGuardCommands::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class DrushPaymentCheckTest extends EnvironmentGuardBrowserTestBase {

  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'environment_guard',
    'environment_guard_test',
    'commerce_payment',
    'commerce_payment_example',
  ];

  /**
   * A made-up key in a live format.
   */
  private const LIVE_KEY = 'sk_live_AcmeMadeUpKey0123456789';

  /**
   * Runs the check and decodes its JSON.
   *
   * @param int $expected_exit
   *   The expected exit code.
   *
   * @return array<string, list<array<string, string>>>
   *   Findings grouped by ID.
   */
  private function check(int $expected_exit): array {
    $this->drush('environment-guard:check', [], ['format' => 'json'], NULL, NULL, $expected_exit);
    $findings = [];
    foreach (json_decode($this->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR) as $row) {
      $findings[$row['id']][] = $row;
    }
    return $findings;
  }

  /**
   * Stores a gateway as production would.
   */
  private function gateway(string $id, string $key): void {
    PaymentGateway::create([
      'id' => $id,
      'label' => ucfirst($id),
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => $key, 'mode' => 'live', 'payment_method_types' => ['credit_card']],
    ])->save();
  }

  /**
   * A sandbox gateway passes; nothing else here is wrong.
   */
  public function testSandboxGatewayPasses(): void {
    $this->gateway('card', 'acme-test-key');
    $findings = $this->check(0);
    $this->assertSame('ok', $findings['payment.test'][0]['severity']);
  }

  /**
   * A gateway the guard disables still fails the check for its live key.
   */
  public function testDisabledLiveKeyedGatewayFails(): void {
    $this->gateway('live_keyed', self::LIVE_KEY);
    $findings = $this->check(1);
    $this->assertSame('error', $findings['payment.live_credentials'][0]['severity']);
    $this->assertStringContainsString('blanks its credentials here', $findings['payment.live_credentials'][0]['description']);
    $this->assertSame('error', $findings['credentials.live'][0]['severity']);
    $this->assertArrayNotHasKey('payment.disabled', $findings, 'Disabled is not reported as safe.');
    $this->assertStringNotContainsString(self::LIVE_KEY, $this->getOutput(), 'The key is never printed.');
  }

  /**
   * A live key from settings.php fails the check too.
   */
  public function testSettingsPhpLiveKeyFails(): void {
    $this->gateway('card', 'acme-test-key');
    $this->writeSettings([
      'config' => [
        PaymentGatewayOverrides::PREFIX . 'card' => [
          'configuration' => [
            'api_key' => (object) ['value' => self::LIVE_KEY, 'required' => TRUE],
          ],
        ],
      ],
    ]);
    $findings = $this->check(1);
    $this->assertSame('error', $findings['payment.live_credentials'][0]['severity']);
    $this->assertStringContainsString('from settings.php', $findings['payment.live_credentials'][0]['title']);
    $this->assertSame('error', $findings['payment.settings_override'][0]['severity']);
  }

}
