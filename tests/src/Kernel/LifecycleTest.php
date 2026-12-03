<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface;
use Drupal\environment_guard\Environment\EnvironmentVariables;
use Drupal\environment_guard\Marker\CloneMarker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests wiring, install and uninstall.
 */
#[CoversClass(EnvironmentVariables::class)]
#[CoversClass(CloneMarker::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class LifecycleTest extends EnvironmentGuardKernelTestBase {

  /**
   * Detectors are registered and asked in priority order.
   */
  public function testDetectorOrder(): void {
    $ids = array_map(static fn (EnvironmentDetectorInterface $d): string => $d->id(), $this->container->get('environment_guard.environment_resolver')->getDetectors());
    $this->assertSame([
      'environment_guard_variable',
      'variable',
      'ddev',
      'lando',
      'tugboat',
      'pantheon',
      'acquia',
      'platformsh',
      'lagoon',
    ], $ids);
  }

  /**
   * Without Commerce nothing payment-related is registered or reported.
   */
  public function testWithoutCommerce(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('commerce_payment'));
    $this->assertNotContains('environment_guard.payment_gateway_overrides', $this->container->getServiceIds());
    $this->assertSame([], $this->container->get('environment_guard.check.payment')->run());
    // Loading configuration works as without the module.
    $this->assertSame('block', $this->config('environment_guard.settings')->get('policies.development.mail.mode'));
  }

  /**
   * The real reader finds variables wherever PHP put them.
   */
  public function testRealVariables(): void {
    $reader = new EnvironmentVariables();
    putenv('ENVIRONMENT_GUARD_TEST_A=from-getenv');
    $_SERVER['ENVIRONMENT_GUARD_TEST_B'] = 'from-server';
    $_ENV['ENVIRONMENT_GUARD_TEST_C'] = ' from-env ';
    $_SERVER['ENVIRONMENT_GUARD_TEST_D'] = ['not', 'scalar'];
    try {
      $this->assertSame('from-getenv', $reader->get('ENVIRONMENT_GUARD_TEST_A'));
      $this->assertSame('from-server', $reader->get('ENVIRONMENT_GUARD_TEST_B'));
      $this->assertSame('from-env', $reader->get('ENVIRONMENT_GUARD_TEST_C'));
      $this->assertNull($reader->get('ENVIRONMENT_GUARD_TEST_D'));
      $this->assertNull($reader->get('ENVIRONMENT_GUARD_TEST_MISSING'));
    }
    finally {
      putenv('ENVIRONMENT_GUARD_TEST_A');
      unset($_SERVER['ENVIRONMENT_GUARD_TEST_B'], $_ENV['ENVIRONMENT_GUARD_TEST_C'], $_SERVER['ENVIRONMENT_GUARD_TEST_D']);
    }
  }

  /**
   * Production writes nothing but the one marker row.
   */
  public function testProductionWritesOnlyTheMarker(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'block'],
      'cron' => ['disabled_modules' => ['*'], 'disabled_queues' => ['*']],
    ]);
    $this->setEnvironment('production', 'live');
    $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->deleteAll();

    $this->container->get('plugin.manager.mail')->mail('environment_guard_test', 'order', 'jane@example.net', 'en');
    $this->container->get('cron')->run();
    $this->container->get('environment_guard.activity')->destruct();

    $this->assertSame([], $this->container->get('environment_guard.activity')->getActivity());
    $stored = $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->getAll();
    $this->assertSame(['marker'], array_keys($stored));
    $this->assertSame('live', $stored['marker']['name']);

    // A second run on the same environment writes nothing new.
    $recorded = $stored['marker']['recorded'];
    $this->assertFalse($this->container->get('environment_guard.clone_marker')->update());
    $this->assertSame($recorded, $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->get('marker')['recorded']);

    // A command line that cannot see the environment records nothing, so
    // production's record does not flip and no move is noted.
    $this->setUnknownEnvironment();
    $this->assertFalse($this->container->get('environment_guard.clone_marker')->update());
    $stored = $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->getAll();
    $this->assertSame(['marker'], array_keys($stored));
    $this->assertSame('live', $stored['marker']['name']);
  }

  /**
   * Uninstalling removes everything the module stored.
   */
  public function testUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $this->container->get('environment_guard.clone_marker')->update();
    $this->container->get('environment_guard.activity')->record(ActivityRecorder::HTTP_BLOCKED, 'erp.example.com', $this->container->get('environment_guard.environment_resolver')->getEnvironment(), 'x');
    $this->container->get('environment_guard.activity')->destruct();
    $this->container->get('environment_guard.credential_scan')->scan();
    $this->assertTrue($this->container->get('database')->schema()->tableExists(ActivityRecorder::TABLE));

    $this->container->get('module_installer')->uninstall(['environment_guard_test', 'environment_guard']);

    $this->assertFalse($this->container->get('database')->schema()->tableExists(ActivityRecorder::TABLE));
    $this->assertSame([], $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->getAll());
    $this->assertTrue($this->config('environment_guard.settings')->isNew());
    $this->assertFalse($this->container->has('environment_guard.environment_resolver'));
  }

}
