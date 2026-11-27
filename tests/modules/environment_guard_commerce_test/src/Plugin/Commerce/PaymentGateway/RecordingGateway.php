<?php

declare(strict_types=1);

namespace Drupal\environment_guard_commerce_test\Plugin\Commerce\PaymentGateway;

use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Exception\AuthenticationException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OnsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsAuthorizationsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\commerce_price\Price;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A gateway whose every server-side operation "calls the provider".
 *
 * Instead of a provider SDK, each call is recorded in state with the key and
 * mode it would use. Like a real SDK, a call without a key is refused before
 * anything is sent. A "secret_key" that names a Key module key is resolved
 * at call time, as key-aware gateways do.
 */
#[CommercePaymentGateway(
  id: 'environment_guard_recording',
  label: new TranslatableMarkup('Recording gateway'),
  display_label: new TranslatableMarkup('Recording gateway'),
  payment_method_types: ['credit_card'],
  requires_billing_information: FALSE,
)]
final class RecordingGateway extends OnsitePaymentGatewayBase implements SupportsAuthorizationsInterface, SupportsRefundsInterface {

  /**
   * The state key holding the calls that reached the "provider".
   */
  public const CALLS = 'environment_guard_commerce_test.provider_calls';

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The key repository, when the Key module is installed.
   */
  protected ?object $keyRepository = NULL;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    $instance->keyRepository = $container->has('key.repository') ? $container->get('key.repository') : NULL;
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The defaults.
   */
  public function defaultConfiguration(): array {
    return [
      'secret_key' => '',
      'credentials' => ['client_secret' => ''],
      'transaction_type' => 'capture',
    ] + parent::defaultConfiguration();
  }

  /**
   * Calls the "provider" with the configured credentials.
   */
  private function call(string $operation): void {
    $key = (string) ($this->configuration['secret_key'] ?? '');
    if ($key !== '' && $this->keyRepository !== NULL && method_exists($this->keyRepository, 'getKey')) {
      $stored = $this->keyRepository->getKey($key);
      if (is_object($stored) && method_exists($stored, 'getKeyValue')) {
        $key = (string) $stored->getKeyValue();
      }
    }
    if ($key === '') {
      throw new AuthenticationException('No API key provided.');
    }
    $calls = $this->state->get(self::CALLS, []);
    $calls[] = ['operation' => $operation, 'key' => $key, 'mode' => $this->getMode()];
    $this->state->set(self::CALLS, $calls);
  }

  /**
   * {@inheritdoc}
   */
  public function createPayment(PaymentInterface $payment, $capture = TRUE): void {
    $this->call('charge');
    $payment->setState($capture ? 'completed' : 'authorization');
    $payment->setRemoteId('ch_recorded');
    $payment->save();
  }

  /**
   * {@inheritdoc}
   */
  public function capturePayment(PaymentInterface $payment, ?Price $amount = NULL): void {
    $this->call('capture');
  }

  /**
   * {@inheritdoc}
   */
  public function voidPayment(PaymentInterface $payment): void {
    $this->call('void');
  }

  /**
   * {@inheritdoc}
   */
  public function refundPayment(PaymentInterface $payment, ?Price $amount = NULL): void {
    $this->call('refund');
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\commerce_payment\Entity\PaymentMethodInterface $payment_method
   *   The payment method.
   * @param array<string, mixed> $payment_details
   *   The details.
   */
  public function createPaymentMethod(PaymentMethodInterface $payment_method, array $payment_details): void {
    $this->call('create_method');
  }

  /**
   * {@inheritdoc}
   */
  public function deletePaymentMethod(PaymentMethodInterface $payment_method): void {
    $this->call('delete_method');
    $payment_method->delete();
  }

}
