<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * What happens to Commerce payment gateways.
 */
enum PaymentMode: string {

  // Gateways keep their stored mode.
  case Allow = 'allow';
  // Gateways run in test mode; a gateway without a test mode is disabled.
  case Test = 'test';
  // Gateways are disabled.
  case Disable = 'disable';

}
