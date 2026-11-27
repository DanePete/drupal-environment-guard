<?php

declare(strict_types=1);

namespace Drupal\environment_guard\EventSubscriber;

use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses webhook routes on environments that do not own them.
 *
 * Decided per request from the route name, after routing. Altering the
 * routes instead would store the decision in the router table, which a
 * database clone carries from production.
 */
final class WebhookGuardSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a WebhookGuardSubscriber.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Activity\ActivityRecorder $activity
   *   The activity recorder.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   The page cache kill switch.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ActivityRecorder $activity,
    protected KillSwitch $pageCacheKillSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Directly after the router listener (32), before access checks (8), so
    // a refused webhook never reaches its controller or an access callback.
    return [KernelEvents::REQUEST => ['onRequest', 31]];
  }

  /**
   * Answers refused routes with a short, uncacheable response.
   *
   * Sub-requests are refused too: a module that dispatches requests
   * internally (the Subrequests module, a custom batch endpoint) must not
   * reach a refused route that way.
   */
  public function onRequest(RequestEvent $event): void {
    $route = $event->getRequest()->attributes->get('_route');
    if (!is_string($route) || $route === '') {
      return;
    }
    $policy = $this->policies->getActivePolicy();
    if ($policy === NULL || !$policy->webhooks->refusedRoutes->matches($route)) {
      return;
    }

    $this->pageCacheKillSwitch->trigger();
    $this->activity->record(
      ActivityRecorder::WEBHOOK_REFUSED,
      $route,
      $policy->environment,
      'Refused a request to the @item route on the @environment environment.',
    );
    $status = $policy->webhooks->effectiveStatusCode();
    $body = $status === 204 ? '' : "This environment does not accept this webhook.\n";
    $event->setResponse(new Response($body, $status, [
      'Content-Type' => 'text/plain; charset=utf-8',
      'Cache-Control' => 'no-store, private',
      'X-Environment-Guard' => 'refused',
    ]));
  }

}
