<?php

declare(strict_types=1);

namespace Drupal\environment_guard_commerce_test\Plugin\Commerce\PaymentGateway;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\PaymentGatewayBase;

/**
 * A gateway with "sandbox" and "production" modes and no "test" mode.
 */
#[CommercePaymentGateway(
  id: 'environment_guard_sandbox_production',
  label: new TranslatableMarkup('Sandbox/production gateway'),
  display_label: new TranslatableMarkup('Sandbox/production gateway'),
  modes: [
    'sandbox' => new TranslatableMarkup('Sandbox'),
    'production' => new TranslatableMarkup('Production'),
  ],
  requires_billing_information: FALSE,
)]
final class SandboxProductionGateway extends PaymentGatewayBase {

}
