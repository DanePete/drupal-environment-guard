<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\EventSubscriber\WebhookGuardSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests that a refused route cannot be reached through a sub-request.
 *
 * The Subrequests module, or a custom batch endpoint, can dispatch requests
 * internally; real HTTP requests are covered by WebhookRefusalTest.
 */
#[CoversClass(WebhookGuardSubscriber::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class WebhookSubRequestTest extends EnvironmentGuardKernelTestBase {

  /**
   * Runs the subscriber for a request to a route.
   */
  private function dispatch(string $route, int $type): RequestEvent {
    $request = Request::create('/payment/notify/acme');
    $request->attributes->set('_route', $route);
    $event = new RequestEvent($this->container->get('http_kernel'), $request, $type);
    $this->container->get('environment_guard.webhook_subscriber')->onRequest($event);
    return $event;
  }

  /**
   * Main requests and sub-requests to a refused route are both refused.
   */
  public function testSubRequestRefused(): void {
    foreach ([HttpKernelInterface::MAIN_REQUEST, HttpKernelInterface::SUB_REQUEST] as $type) {
      $event = $this->dispatch('commerce_payment.notify', $type);
      $this->assertTrue($event->hasResponse(), "Request type $type.");
      $this->assertSame(403, $event->getResponse()->getStatusCode());
    }
    $this->assertFalse($this->dispatch('system.cron', HttpKernelInterface::SUB_REQUEST)->hasResponse(), 'Other routes pass.');

    $this->setEnvironment('production', 'live');
    $this->assertFalse($this->dispatch('commerce_payment.notify', HttpKernelInterface::SUB_REQUEST)->hasResponse(), 'Production accepts it.');
  }

}
