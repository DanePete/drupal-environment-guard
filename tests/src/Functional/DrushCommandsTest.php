<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\environment_guard\Drush\Commands\EnvironmentGuardCommands;
use Drupal\environment_guard\Marker\CloneMarker;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands, including their exit codes.
 */
#[CoversClass(EnvironmentGuardCommands::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends EnvironmentGuardBrowserTestBase {

  use DrushTestTrait;

  /**
   * Runs the check and decodes its JSON.
   *
   * @param array<string, mixed> $options
   *   Extra options.
   * @param int $expected_exit
   *   The expected exit code.
   *
   * @return array<string, array<string, string>>
   *   Findings keyed by ID.
   */
  private function check(array $options, int $expected_exit): array {
    $this->drush('environment-guard:check', [], $options + ['format' => 'json'], NULL, NULL, $expected_exit);
    $rows = json_decode($this->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR);
    return array_column($rows, NULL, 'id');
  }

  /**
   * Lockdown exits 1 and says why.
   */
  public function testCheckFailsOnDanger(): void {
    $this->setSiteEnvironment(['environment' => 'mystery']);
    $findings = $this->check([], 1);
    $this->assertSame('error', $findings['environment.lockdown']['severity']);
    $this->assertSame('environment', $findings['environment.lockdown']['check']);
  }

  /**
   * A well-configured copy passes; --fail-on-warning fails on warnings.
   */
  public function testCheckStrict(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test']],
      'http' => ['mode' => 'denylist', 'denied_hosts' => ['erp.example.com']],
    ]);
    $findings = $this->check([], 0);
    $this->assertSame('ok', $findings['environment.detected']['severity']);
    $this->assertArrayNotHasKey('http.denylist_empty', $findings);

    $this->setPolicy('development', ['http' => ['mode' => 'denylist', 'denied_hosts' => []]]);
    $this->check([], 0);
    $findings = $this->check(['fail-on-warning' => NULL], 1);
    $this->assertSame('warning', $findings['http.denylist_empty']['severity']);
  }

  /**
   * Records the production marker a database copied from production has.
   */
  private function copyOfProduction(): void {
    $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->set('marker', [
      'name' => 'live',
      'type' => 'production',
      'recorded' => 1700000000,
    ]);
  }

  /**
   * A copy of production fails the check until it is acknowledged.
   */
  public function testCheckRecordsMoves(): void {
    $this->copyOfProduction();
    $findings = $this->check([], 1);
    $this->assertSame('error', $findings['clone.moved']['severity']);
    $this->assertSame('ok', $findings['queue.empty']['severity'], 'Nothing waits in the queues.');

    $findings = $this->check([], 1);
    $this->assertSame('error', $findings['clone.moved']['severity'], 'The move is remembered, still as a danger.');

    $findings = $this->check(['acknowledge' => NULL], 0);
    $this->assertSame('info', $findings['clone.acknowledged']['severity']);
    $this->assertStringContainsString('came from live', $findings['clone.acknowledged']['title']);
    $findings = $this->check([], 0);
    $this->assertArrayHasKey('clone.same', $findings);
  }

  /**
   * Cron running first (automated_cron, a platform's cron) changes nothing.
   */
  public function testCopyOfProductionFailsAfterCron(): void {
    $this->copyOfProduction();
    $this->drush('cron');
    $findings = $this->check([], 1);
    $this->assertSame('error', $findings['clone.moved']['severity']);
    $this->assertStringContainsString('held until this is acknowledged', $findings['clone.moved']['description']);
  }

  /**
   * Status and activity.
   */
  public function testStatusAndActivity(): void {
    $this->setSiteEnvironment(['environment' => 'live', 'type' => 'production']);
    $this->drush('environment-guard:status', [], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('live', $status['environment']);
    $this->assertSame('production', $status['type']);
    $this->assertSame('settings', $status['source']);
    $this->assertSame('Production: nothing is enforced', $status['policy']);

    $this->drush('environment-guard:activity', [], ['format' => 'json']);
    $this->assertSame([], json_decode($this->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR) ?? []);
  }

}
