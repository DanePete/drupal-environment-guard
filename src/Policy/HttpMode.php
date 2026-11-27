<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * How outbound HTTP requests through Drupal's http_client are filtered.
 */
enum HttpMode: string {

  // Every host may be called.
  case Allow = 'allow';
  // Every host except the denied ones may be called.
  case Denylist = 'denylist';
  // Only the allowed hosts may be called, and never a denied one.
  case Allowlist = 'allowlist';

}
