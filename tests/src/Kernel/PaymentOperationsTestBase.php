<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Entity\PaymentMethod;
use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Exception\AuthenticationException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsAuthorizationsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsCreatingPaymentMethodsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsStoredPaymentMethodsInterface;
use Drupal\commerce_price\Price;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Drupal\environment_guard_commerce_test\Plugin\Commerce\PaymentGateway\RecordingGateway;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\environment_guard\Traits\EnvironmentGuardTestTrait;

/**
 * Base for tests that try every payment operation against a provider.
 *
 * Commerce checks a gateway's status only when it lists gateways for
 * checkout. Every server-side operation calls the plugin of the gateway the
 * payment or payment method references, so each one is tried, the way
 * Commerce's forms and commerce_recurring call them. The recording gateway
 * stands in for a provider SDK.
 */
abstract class PaymentOperationsTestBase extends OrderKernelTestBase {

  use EnvironmentGuardTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'commerce_payment',
    'environment_guard',
    'environment_guard_test',
    'environment_guard_commerce_test',
  ];

  /**
   * A made-up key in a live format.
   */
  protected const LIVE_KEY = 'sk_live_AcmeMadeUpKey0123456789';

  /**
   * A made-up test key.
   */
  protected const TEST_KEY = 'acme-sandbox-key';

  /**
   * IDs of a completed payment, an authorized one and a saved card.
   *
   * @var array{completed: int, authorized: int, method: int}
   */
  protected array $ids;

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
    $this->setEnvironment('production', 'live');
    $this->gateway(self::LIVE_KEY);

    // Production's orders, payments and saved card, copied with the database.
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'state' => 'completed',
      'mail' => 'customer@example.net',
      'uid' => 0,
    ]);
    $order->save();
    $method = PaymentMethod::create([
      'type' => 'credit_card',
      'payment_gateway' => 'acme',
      'card_type' => 'visa',
      'card_number' => '1111',
      'card_exp_month' => 1,
      'card_exp_year' => 2099,
      'remote_id' => 'pm_made_up',
      'reusable' => TRUE,
      'uid' => 0,
    ]);
    $method->save();
    $ids = ['method' => (int) $method->id()];
    foreach (['completed' => 'completed', 'authorized' => 'authorization'] as $key => $state) {
      $payment = Payment::create([
        'type' => 'payment_default',
        'payment_gateway' => 'acme',
        'payment_method' => $method->id(),
        'order_id' => $order->id(),
        'amount' => new Price('10', 'USD'),
        'state' => $state,
        'remote_id' => 'ch_made_up_' . $key,
      ]);
      $payment->save();
      $ids[$key] = (int) $payment->id();
    }
    $this->ids = $ids;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config'][PaymentGatewayOverrides::PREFIX . 'acme']);
    FakeEnvironmentVariables::$values = [];
    parent::tearDown();
  }

  /**
   * Stores the gateway as production would.
   *
   * @param string $key
   *   The secret key, or a Key module key's ID.
   * @param bool $status
   *   Whether it is enabled.
   */
  protected function gateway(string $key, bool $status = TRUE): void {
    // Saved on production, so nothing is restored or overridden.
    $this->setEnvironment('production', 'live');
    $gateway = PaymentGateway::load('acme') ?? PaymentGateway::create([
      'id' => 'acme',
      'label' => 'Acme cards',
      'plugin' => 'environment_guard_recording',
    ]);
    $gateway->setStatus($status);
    $gateway->setPluginConfiguration([
      'mode' => 'live',
      'secret_key' => $key,
      'credentials' => ['client_secret' => 'acme-client-secret'],
      'transaction_type' => 'capture',
      'payment_method_types' => ['credit_card'],
    ]);
    $gateway->save();
  }

  /**
   * Runs every server-side operation, each as Commerce would.
   *
   * @return array<string, string>
   *   "reached" or "refused" by operation.
   */
  protected function runOperations(): array {
    $this->resetGuard();
    $storage = $this->container->get('entity_type.manager');
    $storage->getStorage('commerce_payment_gateway')->resetCache();
    $storage->getStorage('commerce_payment')->resetCache();
    $storage->getStorage('commerce_payment_method')->resetCache();
    $this->container->get('state')->delete(RecordingGateway::CALLS);

    $payment = static fn (int $id): PaymentInterface => Payment::load($id) ?? throw new \LogicException('Missing payment.');
    $method = PaymentMethod::load($this->ids['method']);
    $this->assertInstanceOf(PaymentMethodInterface::class, $method);
    $plugin = static function (PaymentInterface|PaymentMethodInterface $entity): object {
      $gateway = $entity->getPaymentGateway();
      if ($gateway === NULL) {
        throw new \LogicException('Missing gateway.');
      }
      return $gateway->getPlugin();
    };

    $completed = $payment($this->ids['completed']);
    $authorized = $payment($this->ids['authorized']);
    $results = [];
    $attempts = [
      // PaymentRefundForm::submitConfigurationForm().
      'refund' => function () use ($plugin, $completed): void {
        $gateway = $plugin($completed);
        $this->assertInstanceOf(SupportsRefundsInterface::class, $gateway);
        $gateway->refundPayment($completed, new Price('5', 'USD'));
      },
      // PaymentCaptureForm.
      'capture' => function () use ($plugin, $authorized): void {
        $gateway = $plugin($authorized);
        $this->assertInstanceOf(SupportsAuthorizationsInterface::class, $gateway);
        $gateway->capturePayment($authorized);
      },
      // PaymentVoidForm.
      'void' => function () use ($plugin, $authorized): void {
        $gateway = $plugin($authorized);
        $this->assertInstanceOf(SupportsAuthorizationsInterface::class, $gateway);
        $gateway->voidPayment($authorized);
      },
      // commerce_recurring's renewal job, and PaymentProcess for an order
      // that already references the gateway: a charge on a saved card.
      'charge' => function () use ($plugin, $method, $completed): void {
        $gateway = $plugin($method);
        $this->assertInstanceOf(SupportsStoredPaymentMethodsInterface::class, $gateway);
        $renewal = Payment::create([
          'type' => 'payment_default',
          'payment_gateway' => 'acme',
          'payment_method' => $method->id(),
          'order_id' => $completed->getOrderId(),
          'amount' => new Price('10', 'USD'),
        ]);
        $gateway->createPayment($renewal);
      },
      // PaymentMethodAddForm.
      'create_method' => function () use ($plugin, $method): void {
        $gateway = $plugin($method);
        $this->assertInstanceOf(SupportsCreatingPaymentMethodsInterface::class, $gateway);
        $gateway->createPaymentMethod(PaymentMethod::create([
          'type' => 'credit_card',
          'payment_gateway' => 'acme',
          'uid' => 0,
        ]), ['number' => '4111111111111111']);
      },
      // PaymentMethodDeleteForm, which detaches the card at the provider. A
      // card of its own, so the other operations can run again.
      'delete_method' => function () use ($plugin): void {
        $card = PaymentMethod::create([
          'type' => 'credit_card',
          'payment_gateway' => 'acme',
          'card_type' => 'visa',
          'card_number' => '2222',
          'remote_id' => 'pm_made_up_too',
          'reusable' => TRUE,
          'uid' => 0,
        ]);
        $card->save();
        $gateway = $plugin($card);
        $this->assertInstanceOf(SupportsStoredPaymentMethodsInterface::class, $gateway);
        $gateway->deletePaymentMethod($card);
      },
    ];
    foreach ($attempts as $operation => $attempt) {
      try {
        $attempt();
        $results[$operation] = 'reached';
      }
      catch (AuthenticationException) {
        $results[$operation] = 'refused';
      }
    }
    return $results;
  }

  /**
   * The keys the "provider" saw, by operation.
   *
   * @return array<string, string>
   *   "key mode" strings.
   */
  protected function calls(): array {
    $calls = [];
    foreach ($this->container->get('state')->get(RecordingGateway::CALLS, []) as $call) {
      $calls[$call['operation']] = $call['key'] . ' ' . $call['mode'];
    }
    return $calls;
  }

  /**
   * Every operation refused, and nothing reached the provider.
   */
  protected function assertUnreachable(string $message): void {
    $this->assertSame(array_fill_keys(['refund', 'capture', 'void', 'charge', 'create_method', 'delete_method'], 'refused'), $this->runOperations(), $message);
    $this->assertSame([], $this->calls(), $message);
  }

}
