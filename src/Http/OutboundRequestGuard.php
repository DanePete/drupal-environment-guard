<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Http;

use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Policy\HttpMode;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that refuses hosts the environment may not call.
 *
 * Registered with a very low priority so it is pushed last onto
 * Drupal's handler stack: Guzzle runs the last-pushed middleware nearest the
 * transport, after any middleware that rewrites URLs, and redirects followed
 * by Guzzle's redirect middleware pass through it again. Every client from
 * the http_client service or http_client_factory shares this stack; clients
 * an SDK builds itself do not.
 */
final class OutboundRequestGuard {

  /**
   * Constructs an OutboundRequestGuard.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ActivityRecorder $activity,
  ) {}

  /**
   * Returns the middleware.
   */
  public function __invoke(): callable {
    return function (callable $handler): callable {
      return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
        $policy = $this->policies->getActivePolicy();
        if ($policy === NULL || $policy->http->mode === HttpMode::Allow) {
          return $handler($request, $options);
        }
        $host = $request->getUri()->getHost();
        if ($policy->http->allows($host)) {
          return $handler($request, $options);
        }
        $this->activity->record(
          ActivityRecorder::HTTP_BLOCKED,
          $host === '' ? '(no host)' : $host,
          $policy->environment,
          'Blocked an outbound @method request to @item on the @environment environment.',
          ['@method' => $request->getMethod()],
        );
        // The message names the host only: paths and query strings can carry
        // personal data or credentials.
        return Create::rejectionFor(new BlockedRequestException(
          sprintf('Environment Guard blocked an outbound request to "%s": the %s environment does not allow this host.', $host, $policy->environment->name),
          $request,
        ));
      };
    };
  }

}
