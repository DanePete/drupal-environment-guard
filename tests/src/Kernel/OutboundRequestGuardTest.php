<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Http\BlockedRequestException;
use Drupal\environment_guard\Http\OutboundRequestGuard;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Client\RequestExceptionInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests the outbound HTTP guard on Drupal's real handler stack.
 *
 * Guzzle's transport is replaced with a MockHandler, so the handler stack,
 * its configurator and every other middleware are the real ones and no
 * request leaves the test.
 */
#[CoversClass(OutboundRequestGuard::class)]
#[CoversClass(BlockedRequestException::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class OutboundRequestGuardTest extends EnvironmentGuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('http_handler_stack')->setArguments([new Reference('environment_guard_test.mock_handler')]);
  }

  /**
   * The transport.
   */
  private function mock(): MockHandler {
    return $this->container->get('environment_guard_test.mock_handler');
  }

  /**
   * Calls a URL through the site's HTTP client.
   */
  private function get(string $url): \Throwable|int {
    try {
      return $this->container->get('http_client')->request('GET', $url)->getStatusCode();
    }
    catch (\Throwable $e) {
      return $e;
    }
  }

  /**
   * Denied hosts never reach the transport; others do.
   */
  public function testDenylist(): void {
    $this->setPolicy('development', [
      'http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com', '*.payments.example']],
    ]);
    $this->mock()->append(new Response(200), new Response(200));

    $blocked = $this->get('https://erp.example.com/api/orders?customer=jane@example.net');
    $this->assertInstanceOf(BlockedRequestException::class, $blocked);
    $this->assertStringContainsString('"erp.example.com"', $blocked->getMessage());
    $this->assertStringNotContainsString('jane@example.net', $blocked->getMessage(), 'Query strings are not echoed.');
    $this->assertCount(2, $this->mock(), 'Nothing reached the transport.');

    $this->assertInstanceOf(BlockedRequestException::class, $this->get('https://api.payments.example/charge'));
    $this->assertSame(200, $this->get('https://api.example.com/'));
    $this->assertSame('api.example.com', $this->mock()->getLastRequest()?->getUri()->getHost());

    $activity = $this->activity()[ActivityRecorder::HTTP_BLOCKED];
    $this->assertSame(['api.payments.example', 'erp.example.com'], array_column($activity, 'item'));
  }

  /**
   * Existing error handling catches a blocked call as a failed call.
   */
  public function testCaughtAsFailedCall(): void {
    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']]]);
    $client = $this->container->get('http_client');
    $caught = [];
    try {
      $client->request('GET', 'https://erp.example.com/');
    }
    catch (RequestException) {
      $caught[] = 'RequestException';
    }
    try {
      $client->request('GET', 'https://erp.example.com/');
    }
    catch (TransferException) {
      $caught[] = 'TransferException';
    }
    try {
      $client->request('GET', 'https://erp.example.com/');
    }
    catch (GuzzleException) {
      $caught[] = 'GuzzleException';
    }
    try {
      $client->request('GET', 'https://erp.example.com/');
    }
    catch (RequestExceptionInterface) {
      $caught[] = 'RequestExceptionInterface';
    }
    $this->assertSame(['RequestException', 'TransferException', 'GuzzleException', 'RequestExceptionInterface'], $caught);
  }

  /**
   * Allowlist mode refuses everything not listed, and denied hosts still lose.
   */
  public function testAllowlist(): void {
    $this->setPolicy('development', [
      'http' => [
        'mode' => 'allowlist',
        'allowed_hosts' => ['.example.com', '10.0.0.0/8'],
        'denied_hosts' => ['erp.example.com'],
      ],
    ]);
    $this->mock()->append(new Response(200), new Response(200));
    $this->assertSame(200, $this->get('https://api.example.com/'));
    $this->assertSame(200, $this->get('http://10.1.2.3:8983/solr'));
    $this->assertInstanceOf(BlockedRequestException::class, $this->get('https://erp.example.com/'));
    $this->assertInstanceOf(BlockedRequestException::class, $this->get('https://elsewhere.example.org/'));
  }

  /**
   * A redirect from an allowed host to a denied one is caught.
   */
  public function testRedirectToDeniedHost(): void {
    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']]]);
    $this->mock()->append(
      new Response(302, ['Location' => 'https://erp.example.com/steal']),
      new Response(200, [], 'production data'),
    );
    $result = $this->get('https://api.example.com/start');
    $this->assertInstanceOf(BlockedRequestException::class, $result);
    $this->assertCount(1, $this->mock(), 'The redirect target was never requested.');
  }

  /**
   * Clients from the factory and asynchronous requests are covered too.
   */
  public function testFactoryClientsAndAsync(): void {
    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']]]);
    $client = $this->container->get('http_client_factory')->fromOptions(['timeout' => 5]);
    try {
      $client->request('POST', 'https://erp.example.com/orders', ['json' => ['sku' => 'ACME-1']]);
      $this->fail('The request was not blocked.');
    }
    catch (BlockedRequestException $e) {
      $this->assertSame('POST', $e->getRequest()->getMethod());
    }

    $promise = $this->container->get('http_client')->requestAsync('GET', 'https://erp.example.com/');
    $this->assertSame('rejected', $promise->getState());
  }

  /**
   * Lockdown refuses everything except hosts settings.php allows.
   */
  public function testLockdown(): void {
    $this->setUnknownEnvironment();
    $this->mock()->append(new Response(200));
    $this->assertInstanceOf(BlockedRequestException::class, $this->get('https://updates.drupal.org/release-history'));

    $settings = Settings::getAll();
    $settings['environment_guard'] = ['lockdown_allowed_hosts' => ['solr.example.test']];
    new Settings($settings);
    $this->resetGuard();
    $this->assertSame(200, $this->get('https://solr.example.test/'));
  }

  /**
   * Production calls every host, denied or not.
   */
  public function testProductionUntouched(): void {
    $this->setPolicy('development', ['http' => ['mode' => 'allowlist', 'allowed_hosts' => [], 'denied_hosts' => ['*']]]);
    $this->setEnvironment('production', 'live');
    $this->mock()->append(new Response(200));
    $this->assertSame(200, $this->get('https://erp.example.com/api'));
    $this->assertSame('https://erp.example.com/api', (string) $this->mock()->getLastRequest()?->getUri());
    $this->assertSame([], $this->activity());
  }

}
