<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\environment_guard\Config\ConfigCredentialScan;
use Drupal\environment_guard\Mail\MailGuard;
use Drupal\environment_guard\Policy\MailMode;
use Drupal\environment_guard\Policy\MailPolicy;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Guards the performance budgets and query counts at realistic scale.
 *
 * Query counts are exact and always asserted. Time budgets are set well
 * above the measured figures (see the project's best-in-class report), but
 * wall-clock limits can fail on a noisy shared runner for reasons that have
 * nothing to do with the code, so they are enforced only when
 * ENVIRONMENT_GUARD_PERF_REPORT names a file, which also receives the
 * measured figures as JSON.
 */
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class PerformanceBudgetTest extends EnvironmentGuardKernelTestBase {

  /**
   * Measurements, written out at the end when requested.
   *
   * @var array<string, float|int>
   */
  private static array $measured = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('http_handler_stack')->setArguments([new Reference('environment_guard_test.mock_handler')]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $path = getenv('ENVIRONMENT_GUARD_PERF_REPORT');
    if (is_string($path) && $path !== '' && self::$measured) {
      $existing = is_file($path) ? (json_decode((string) file_get_contents($path), TRUE) ?: []) : [];
      file_put_contents($path, json_encode(self::$measured + $existing, JSON_PRETTY_PRINT));
    }
    parent::tearDown();
  }

  /**
   * Checks a time budget when budgets are being measured; records it always.
   */
  private function assertTimeBudget(float $measured, float $limit, string $message = ''): void {
    $this->assertGreaterThanOrEqual(0, $measured);
    $path = getenv('ENVIRONMENT_GUARD_PERF_REPORT');
    if (is_string($path) && $path !== '') {
      $this->assertLessThan($limit, $measured, $message);
    }
  }

  /**
   * Microseconds per call of a callable, best of three rounds.
   */
  private static function microsecondsPerCall(callable $callable, int $calls): float {
    $best = INF;
    for ($round = 0; $round < 3; $round++) {
      $start = hrtime(TRUE);
      for ($i = 0; $i < $calls; $i++) {
        $callable();
      }
      $best = min($best, (hrtime(TRUE) - $start) / 1000 / $calls);
    }
    return round($best, 2);
  }

  /**
   * Counts queries run by a callable.
   */
  private function queries(callable $callable): int {
    $key = 'environment_guard_' . bin2hex(random_bytes(4));
    $log = Database::startLog($key);
    $callable();
    $count = count($log->get($key));
    Database::getConnection()->getLogger()?->clear($key);
    return $count;
  }

  /**
   * Detecting the environment, the only work done on every request.
   */
  public function testDetection(): void {
    $this->setGuardSettings([], ['PANTHEON_ENVIRONMENT' => 'pr-42']);
    $resolver = $this->container->get('environment_guard.environment_resolver');
    $per_call = self::microsecondsPerCall(static function () use ($resolver): void {
      $resolver->reset();
      $resolver->getDetection();
    }, 2000);
    self::$measured['detection_us'] = $per_call;
    $this->assertTimeBudget($per_call, 200, 'Detection costs well under 0.2 ms.');
  }

  /**
   * The webhook check on a route that is not refused.
   */
  public function testWebhookCheckOnOrdinaryRequest(): void {
    $routes = [];
    for ($i = 0; $i < 500; $i++) {
      $routes[] = "acme_$i.webhook";
    }
    $routes[] = 'acme_*.notify';
    $this->setPolicy('development', ['webhooks' => ['refused_routes' => $routes, 'status_code' => 403]]);
    $subscriber = $this->container->get('environment_guard.webhook_subscriber');
    $kernel = $this->container->get('http_kernel');
    $request = Request::create('/node/1');
    $request->attributes->set('_route', 'entity.node.canonical');
    $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

    // Warm: the policy is built once per request.
    $subscriber->onRequest($event);
    $this->assertSame(0, $this->queries(static fn () => $subscriber->onRequest($event)), 'No queries once the policy is built.');
    $per_call = self::microsecondsPerCall(static fn () => $subscriber->onRequest($event), 5000);
    self::$measured['webhook_check_501_patterns_us'] = $per_call;
    $this->assertFalse($event->hasResponse());
    $this->assertTimeBudget($per_call, 100);

    // Building the policy from configuration: at most one read.
    $this->container->get('environment_guard.policy_resolver')->reset();
    $this->assertLessThanOrEqual(1, $this->queries(static fn () => $subscriber->onRequest($event)));
  }

  /**
   * Production does no database work at all to decide it is production.
   */
  public function testProductionQueries(): void {
    $this->setEnvironment('production', 'live');
    $policies = $this->container->get('environment_guard.policy_resolver');
    $subscriber = $this->container->get('environment_guard.webhook_subscriber');
    $request = Request::create('/');
    $request->attributes->set('_route', 'commerce_payment.notify');
    $event = new RequestEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST);
    $this->assertSame(0, $this->queries(static function () use ($policies, $subscriber, $event): void {
      $policies->getActivePolicy();
      $subscriber->onRequest($event);
    }));
    $this->assertFalse($event->hasResponse());
  }

  /**
   * The outbound guard against a long refused-host list.
   */
  public function testOutboundOverhead(): void {
    $hosts = [];
    for ($i = 0; $i < 1000; $i++) {
      $hosts[] = "api$i.erp.example.com";
    }
    $hosts[] = '*.payments.example';
    $hosts[] = '10.0.0.0/8';
    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => $hosts]]);
    $mock = $this->container->get('environment_guard_test.mock_handler');
    $client = $this->container->get('http_client');

    $calls = 500;
    $run = static function () use ($mock, $client, $calls): float {
      for ($i = 0; $i < $calls; $i++) {
        $mock->append(new Response(200));
      }
      $start = hrtime(TRUE);
      for ($i = 0; $i < $calls; $i++) {
        $client->request('GET', 'https://api.example.com/v1/items');
      }
      return (hrtime(TRUE) - $start) / 1000 / $calls;
    };
    $run();
    $guarded = min($run(), $run());
    $this->setEnvironment('production', 'live');
    $run();
    $unguarded = min($run(), $run());
    $overhead = round(max(0.0, $guarded - $unguarded), 2);
    self::$measured['outbound_overhead_1002_patterns_us'] = $overhead;
    self::$measured['outbound_request_mocked_us'] = round($unguarded, 2);
    $this->assertTimeBudget($overhead, 150, 'The guard adds well under 0.15 ms to an outbound call.');
  }

  /**
   * Deciding a message with many recipients against many patterns.
   */
  public function testMailDecision(): void {
    $allowed = ['*@acme.example'];
    for ($i = 0; $i < 1000; $i++) {
      $allowed[] = "staff$i@acme.example";
    }
    $policy = new MailPolicy(MailMode::Reroute, ['qa@example.test'], $allowed);
    $to = [];
    for ($i = 0; $i < 100; $i++) {
      $to[] = "Customer $i <customer$i@example.net>";
    }
    $per_call = self::microsecondsPerCall(static fn () => MailGuard::decide($policy, $to, ['staff1@acme.example'], []), 50);
    self::$measured['mail_decision_100_recipients_us'] = $per_call;
    $this->assertSame(100, MailGuard::decide($policy, $to)->removed);
    $this->assertTimeBudget($per_call, 20000, 'A 100-recipient message is decided in well under 20 ms.');
  }

  /**
   * Scanning 5,000 configuration objects for credentials.
   */
  public function testCredentialScanAtScale(): void {
    $storage = $this->container->get('config.storage');
    for ($i = 0; $i < 5000; $i++) {
      $storage->write("environment_guard_test.bulk.item$i", [
        'label' => "Item $i",
        'settings' => [
          'endpoint' => "https://api$i.example.com/v1",
          'token' => $i === 4321 ? 'sk_live_AcmeMadeUpKey0123456789' : "plain-$i",
        ],
      ]);
    }
    // The database cache backend, as on a site without Redis or Memcache;
    // kernel tests otherwise cache in memory, which flatters the figures.
    $scan = new ConfigCredentialScan(
      $storage,
      $this->container->get('cache.backend.database')->get('environment_guard_perf'),
      $this->container->get('environment_guard.environment_resolver'),
      $this->container->get('cache_tags.invalidator'),
    );
    $start = hrtime(TRUE);
    $result = $scan->scan(TRUE);
    $fresh_ms = round((hrtime(TRUE) - $start) / 1e6, 1);
    $this->assertGreaterThanOrEqual(5000, $result['scanned']);
    $this->assertSame(['environment_guard_test.bulk.item4321'], array_column($result['live'], 'name'));

    // A new instance, as on the next request.
    $scan = new ConfigCredentialScan(
      $storage,
      $this->container->get('cache.backend.database')->get('environment_guard_perf'),
      $this->container->get('environment_guard.environment_resolver'),
      $this->container->get('cache_tags.invalidator'),
    );
    $start = hrtime(TRUE);
    $cached = $scan->scan();
    $cached_ms = round((hrtime(TRUE) - $start) / 1e6, 2);
    $this->assertSame($result, $cached);
    self::$measured['credential_scan_5000_objects_ms'] = $fresh_ms;
    self::$measured['credential_scan_cached_ms'] = $cached_ms;
    $this->assertTimeBudget($fresh_ms, 10000, 'A fresh scan of 5,000 objects takes well under 10 s.');
    $this->assertTimeBudget($cached_ms, 50, 'The cached result is read in well under 50 ms.');
  }

  /**
   * The full check, as the status report runs it, with a warm scan cache.
   */
  public function testFullCheck(): void {
    $runner = $this->container->get('environment_guard.check_runner');
    $runner->run();
    // As on the next request: nothing memoized in the services.
    $this->resetGuard();
    $start = hrtime(TRUE);
    $runner->run();
    $ms = round((hrtime(TRUE) - $start) / 1e6, 2);
    self::$measured['full_check_warm_ms'] = $ms;
    $this->assertTimeBudget($ms, 250);
  }

  /**
   * Activity writes stay at one query per distinct item.
   */
  public function testActivityWrites(): void {
    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']]]);
    $client = $this->container->get('http_client');
    $recorder = $this->container->get('environment_guard.activity');
    $block = static function (int $times) use ($client): void {
      for ($i = 0; $i < $times; $i++) {
        try {
          $client->request('GET', 'https://erp.example.com/');
        }
        catch (\Throwable) {
          // Blocked, as expected.
        }
      }
    };

    // The first write for a host reads the known items and inserts its row:
    // a single upsert on MySQL, a lookup and a write on SQLite, and one
    // statement more on PostgreSQL.
    $block(1);
    $this->assertLessThanOrEqual(4, $this->queries(static fn () => $recorder->destruct()));

    // Later writes update the row. 200 calls cost no more than one does:
    // writes grow with the number of distinct items, never with calls.
    $block(200);
    $many = $this->queries(static fn () => $recorder->destruct());
    $block(1);
    $one = $this->queries(static fn () => $recorder->destruct());
    $this->assertLessThanOrEqual(4, $many);
    $this->assertLessThanOrEqual($one, $many);
    $this->assertSame(202, $recorder->getActivity()['http_blocked'][0]['count']);
  }

}
