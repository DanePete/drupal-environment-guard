<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a gateway the guard disables cannot reach its provider.
 */
#[CoversClass(PaymentGatewayOverrides::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class PaymentOperationsTest extends PaymentOperationsTestBase {

  /**
   * Production reaches its provider with its live key, as always.
   */
  public function testProductionUntouched(): void {
    $this->setEnvironment('production', 'live');
    $this->assertSame(array_fill_keys(['refund', 'capture', 'void', 'charge', 'create_method', 'delete_method'], 'reached'), $this->runOperations());
    $this->assertSame(array_fill_keys(['refund', 'capture', 'void', 'charge', 'create_method', 'delete_method'], self::LIVE_KEY . ' live'), $this->calls());
  }

  /**
   * A live-keyed gateway is disabled, and no operation reaches the provider.
   */
  public function testLiveKeyedGateway(): void {
    $this->setEnvironment('development', 'dev');
    $this->assertUnreachable('Live key, test mode policy.');
    $gateway = PaymentGateway::load('acme');
    $this->assertNotNull($gateway);
    $this->assertFalse($gateway->status());
    $configuration = $gateway->getPluginConfiguration();
    $this->assertSame('test', $configuration['mode']);
    $this->assertSame('', $configuration['secret_key']);
    $this->assertSame('', $configuration['credentials']['client_secret'], 'Nested credentials are blanked.');
    $this->assertSame('', $configuration['transaction_type'], 'Every string that is not structural is blanked.');
    $this->assertSame(['credit_card'], $configuration['payment_method_types'], 'Structural values are kept.');
  }

  /**
   * Disable mode and lockdown blank a gateway with a test key too.
   */
  public function testDisableModeAndLockdown(): void {
    $this->gateway(self::TEST_KEY);
    $this->setEnvironment('development', 'dev');
    $this->setPolicy('development', ['payment' => ['mode' => 'disable', 'disable_live_credentials' => TRUE]]);
    $this->assertUnreachable('Disable mode.');

    $this->setUnknownEnvironment();
    $this->assertUnreachable('Lockdown.');
  }

  /**
   * A gateway already disabled on production is blanked on the copy too.
   */
  public function testStoredDisabledGateway(): void {
    $this->gateway(self::TEST_KEY, FALSE);
    $this->setEnvironment('development', 'dev');
    $this->assertUnreachable('A retired gateway with old payments.');
  }

  /**
   * A live key from settings.php is caught as well.
   */
  public function testSettingsPhpLiveKey(): void {
    $this->gateway(self::TEST_KEY);
    $GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'acme']['configuration']['secret_key'] = self::LIVE_KEY;
    $GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'acme']['status'] = TRUE;
    $this->setEnvironment('development', 'dev');
    $this->assertUnreachable('settings.php live key.');
    $entry = $GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'acme'] ?? [];
    $this->assertArrayNotHasKey('status', $entry, 'What the guard overrules is taken out of $config.');
    $this->assertArrayNotHasKey('secret_key', $entry['configuration'] ?? []);
  }

  /**
   * A sandbox gateway keeps working on a copy, in test mode.
   */
  public function testSandboxGatewayStillWorks(): void {
    $this->gateway(self::TEST_KEY);
    $this->setEnvironment('development', 'dev');
    $this->assertSame(array_fill_keys(['refund', 'capture', 'void', 'charge', 'create_method', 'delete_method'], 'reached'), $this->runOperations());
    $this->assertSame(array_fill_keys(['refund', 'capture', 'void', 'charge', 'create_method', 'delete_method'], self::TEST_KEY . ' test'), $this->calls());
  }

}
