<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Http;

use GuzzleHttp\Exception\RequestException;

/**
 * Thrown when the environment's policy forbids an outbound host.
 *
 * Extends RequestException, the type most Drupal code already catches for a
 * failed call (as do catches of GuzzleException and TransferException), so a
 * blocked call fails the same way an unreachable service would rather than
 * as an uncaught error.
 */
final class BlockedRequestException extends RequestException {

}
