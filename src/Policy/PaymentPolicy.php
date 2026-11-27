<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * The payment gateway part of a policy.
 */
final class PaymentPolicy {

  /**
   * Constructs a PaymentPolicy.
   *
   * @param \Drupal\environment_guard\Policy\PaymentMode $mode
   *   The mode.
   * @param bool $disableLiveCredentials
   *   In test mode, also disable gateways whose stored credentials look live.
   *   Some gateways (Stripe among them) decide live or test from the key, not
   *   from the mode setting, so test mode alone would still charge cards.
   */
  public function __construct(
    public readonly PaymentMode $mode,
    public readonly bool $disableLiveCredentials = TRUE,
  ) {}

}
