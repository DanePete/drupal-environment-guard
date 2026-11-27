<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_price\Price;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\Severity;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\environment_guard\Traits\EnvironmentGuardTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression tests for live payment keys on a copy.
 *
 * Each test started as a reproduction from the independent review, written
 * to pass while the gap was open; the assertions now state the fixed
 * behavior.
 */
#[CoversClass(PaymentGatewayOverrides::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class PaymentCredentialRegressionTest extends OrderKernelTestBase {

  use EnvironmentGuardTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'commerce_payment',
    'commerce_payment_example',
    'environment_guard',
    'environment_guard_test',
  ];

  /**
   * A made-up key in a live format.
   */
  private const LIVE_KEY = 'sk_live_AcmeMadeUpKey0123456789';

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('environment_guard.variables', FakeEnvironmentVariables::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    FakeEnvironmentVariables::$values = [];
    parent::setUp();
    $this->installSchema('environment_guard', ['environment_guard_activity']);
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_payment_method');
    $this->installConfig(['commerce_payment', 'environment_guard']);
    PaymentGateway::create([
      'id' => 'live_keyed',
      'label' => 'Live keyed',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => self::LIVE_KEY, 'mode' => 'live', 'payment_method_types' => ['credit_card']],
    ])->save();
    PaymentGateway::create([
      'id' => 'card',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => ['api_key' => 'acme-test-key', 'mode' => 'live', 'payment_method_types' => ['credit_card']],
    ])->save();
    $this->setEnvironment('development', 'dev');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'card']);
    FakeEnvironmentVariables::$values = [];
    parent::tearDown();
  }

  /**
   * A gateway the guard disables keeps no live key for any operation.
   */
  public function testDisabledGatewayHoldsNoLiveKey(): void {
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'state' => 'completed',
      'mail' => 'customer@example.net',
      'uid' => 0,
    ]);
    $order->save();
    $payment = Payment::create([
      'type' => 'payment_default',
      'payment_gateway' => 'live_keyed',
      'order_id' => $order->id(),
      'amount' => new Price('10', 'USD'),
      'state' => 'completed',
      'remote_id' => 'ch_made_up',
    ]);
    $payment->save();

    $this->resetGuard();
    $payment = Payment::load($payment->id());
    $this->assertInstanceOf(PaymentInterface::class, $payment);
    $gateway = $payment->getPaymentGateway();
    $this->assertNotNull($gateway);
    $this->assertFalse($gateway->status(), 'The guard disables the gateway.');
    $configuration = $gateway->getPlugin()->getConfiguration();
    $this->assertSame('', $configuration['api_key'], 'The plugin no longer carries the live key.');
    $this->assertSame('test', $configuration['mode']);
  }

  /**
   * The post-clone check calls a live-keyed gateway a danger: exit code 1.
   */
  public function testCheckReportsLiveKeyedGatewayAsDanger(): void {
    $findings = $this->container->get('environment_guard.check_runner')->run();
    $ids = array_map(static fn (Finding $f): string => $f->id . '=' . $f->severity->value, $findings);
    $this->assertSame(Severity::Error, CheckRunner::worst($findings), 'Findings: ' . implode(', ', $ids));
    $this->assertContains('credentials.live=' . Severity::Error->value, $ids);
    $this->assertContains('payment.live_credentials=' . Severity::Error->value, $ids);
    $this->assertNotContains('payment.disabled=' . Severity::Ok->value, $ids, 'Disabled is not reported as safe.');
  }

  /**
   * A live key supplied by settings.php is neutralized, and the check says so.
   */
  public function testSettingsPhpLiveKeyIsSeen(): void {
    $GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'card']['configuration']['api_key'] = self::LIVE_KEY;
    $this->resetGuard();
    $this->container->get('entity_type.manager')->getStorage('commerce_payment_gateway')->resetCache();
    $gateway = PaymentGateway::load('card');
    $this->assertNotNull($gateway);
    $this->assertFalse($gateway->status(), 'A live key from settings.php disables the gateway too.');
    $this->assertSame('', $gateway->getPluginConfiguration()['api_key'], 'The settings.php key does not reach the plugin.');
    $this->assertSame('test', $gateway->getPluginConfiguration()['mode']);

    $findings = $this->container->get('environment_guard.check.payment')->run();
    $card = array_values(array_filter($findings, static fn (Finding $f): bool => str_contains((string) $f->title, 'Card')));
    $severities = array_map(static fn (Finding $f): string => $f->id . '=' . $f->severity->value, $card);
    $this->assertContains('payment.live_credentials=' . Severity::Error->value, $severities);
    $this->assertContains('payment.settings_override=' . Severity::Error->value, $severities);
  }

  /**
   * Saving an overridden gateway keeps the stored values, so cex is clean.
   */
  public function testSaveKeepsStoredValues(): void {
    $this->resetGuard();
    $gateway = PaymentGateway::load('card');
    $this->assertNotNull($gateway);
    $gateway->save();
    $stored = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . 'card');
    $this->assertIsArray($stored);
    $this->assertSame('live', $stored['configuration']['mode'], 'Test mode was not written.');
    $live = PaymentGateway::load('live_keyed');
    $this->assertNotNull($live);
    $live->save();
    $stored = $this->container->get('config.storage')->read(PaymentGatewayOverrides::PREFIX . 'live_keyed');
    $this->assertIsArray($stored);
    $this->assertTrue($stored['status'], '"Disabled" was not written.');
    $this->assertSame(self::LIVE_KEY, $stored['configuration']['api_key'], 'The blanked key was not written.');
    $this->assertSame('live', $stored['configuration']['mode']);
  }

}
