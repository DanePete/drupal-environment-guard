<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\Tests\environment_guard\Traits\OptionalModuleTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests live keys that the Key module supplies to a gateway.
 *
 * Key can put a key's value into configuration through its own override,
 * or a gateway can store a key's ID and read the value when it calls the
 * provider. Either way the stored configuration holds no live key.
 */
#[CoversClass(PaymentGatewayOverrides::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class PaymentKeyModuleTest extends PaymentOperationsTestBase {

  use OptionalModuleTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'key',
    'commerce_payment',
    'environment_guard',
    'environment_guard_test',
    'environment_guard_commerce_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::skipUnlessModulesUsable(['key']);
    parent::setUp();
    $storage = $this->container->get('entity_type.manager')->getStorage('key');
    $storage->create([
      'id' => 'acme_live',
      'label' => 'Acme live key',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => self::LIVE_KEY],
    ])->save();
  }

  /**
   * The payment check's findings as "id=severity" strings.
   *
   * @return list<string>
   *   The findings.
   */
  private function paymentFindings(): array {
    $this->resetGuard();
    return array_map(static fn (Finding $f): string => $f->id . '=' . $f->severity->value, $this->container->get('environment_guard.check.payment')->run());
  }

  /**
   * A gateway that stores a key's ID and reads the key when it calls.
   */
  public function testKeyReference(): void {
    $this->gateway('acme_live');
    $this->setEnvironment('production', 'live');
    $this->assertSame('reached', $this->runOperations()['refund'], 'The reference works on production.');
    $this->assertSame(self::LIVE_KEY . ' live', $this->calls()['refund']);

    $this->setEnvironment('development', 'dev');
    $this->assertUnreachable('A live key behind a Key reference.');
    $this->assertContains('payment.live_credentials=error', $this->paymentFindings());
  }

  /**
   * A key put into the gateway's configuration by a Key override.
   */
  public function testKeyConfigOverride(): void {
    $this->gateway('');
    $this->container->get('entity_type.manager')->getStorage('key_config_override')->create([
      'id' => 'acme_secret',
      'label' => 'Acme secret',
      'config_type' => 'commerce_payment_gateway',
      'config_prefix' => 'commerce_payment.commerce_payment_gateway',
      'config_name' => 'acme',
      'config_item' => 'configuration.secret_key',
      'key_id' => 'acme_live',
    ])->save();
    $this->container->get('key.config_override')->resetMapping();

    $this->setEnvironment('production', 'live');
    $this->assertSame('reached', $this->runOperations()['refund'], 'The override works on production.');
    $this->assertSame(self::LIVE_KEY . ' live', $this->calls()['refund']);

    $this->setEnvironment('development', 'dev');
    $this->assertUnreachable('A live key from a Key override.');
    $gateway = PaymentGateway::load('acme');
    $this->assertNotNull($gateway);
    $this->assertSame('', $gateway->getPluginConfiguration()['secret_key'], "The guard's override outranks Key's.");
    $this->assertContains('payment.live_credentials=error', $this->paymentFindings());
  }

}
