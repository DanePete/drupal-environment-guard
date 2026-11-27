<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * The webhook part of a policy.
 */
final class WebhookPolicy {

  /**
   * Status codes a refusal may answer with.
   *
   * 403, 404, 410 and 503 tell the sender it failed; most providers retry and
   * eventually disable the endpoint. 200, 202 and 204 acknowledge and drop,
   * for providers that should stop retrying.
   */
  public const STATUS_CODES = [403, 404, 410, 503, 200, 202, 204];

  /**
   * Route name patterns that are refused.
   */
  public readonly PatternList $refusedRoutes;

  /**
   * Constructs a WebhookPolicy.
   *
   * @param list<string> $refusedRoutes
   *   Route name patterns.
   * @param int $statusCode
   *   The response status code; anything not in STATUS_CODES becomes 403.
   */
  public function __construct(
    array $refusedRoutes = [],
    public readonly int $statusCode = 403,
  ) {
    $this->refusedRoutes = new PatternList($refusedRoutes);
  }

  /**
   * The status code that is actually sent.
   */
  public function effectiveStatusCode(): int {
    return in_array($this->statusCode, self::STATUS_CODES, TRUE) ? $this->statusCode : 403;
  }

}
