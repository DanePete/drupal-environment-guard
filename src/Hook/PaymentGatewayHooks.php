<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;

/**
 * Commerce payment gateway hook implementations.
 *
 * Defined as a service by EnvironmentGuardServiceProvider, which passes the
 * override only when Commerce Payment is installed.
 */
final class PaymentGatewayHooks {

  /**
   * Constructs a PaymentGatewayHooks object.
   *
   * @param \Drupal\environment_guard\Payment\PaymentGatewayOverrides|null $overrides
   *   The gateway override, or NULL without Commerce Payment.
   */
  public function __construct(
    protected ?PaymentGatewayOverrides $overrides = NULL,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for commerce_payment_gateway.
   *
   * Never lets the override be stored, so a configuration export from a
   * copy cannot turn production's gateway off or into test mode.
   */
  #[Hook('commerce_payment_gateway_presave')]
  public function presave(ConfigEntityInterface $gateway): void {
    $this->overrides?->restoreStoredValues($gateway);
  }

}
