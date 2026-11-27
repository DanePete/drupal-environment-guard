<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\CloneCheck;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression test: cron must not downgrade "came from production".
 *
 * Started as a reproduction from the independent review; the assertions now
 * state the fixed behavior.
 */
#[CoversClass(CloneCheck::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class CloneOriginRegressionTest extends EnvironmentGuardKernelTestBase {

  /**
   * Ids and severities of the clone check's findings.
   *
   * @return list<string>
   *   "id=severity" strings.
   */
  private function cloneFindings(): array {
    $findings = $this->container->get('environment_guard.check.clone')->run();
    return array_map(static fn (Finding $f): string => $f->id . '=' . $f->severity->value, $findings);
  }

  /**
   * A copy of production stays a danger until someone acknowledges it.
   *
   * Cron usually runs first (automated_cron, a platform's scheduled cron),
   * and it records the move.
   */
  public function testCronBeforeCheckKeepsProductionOrigin(): void {
    // On production.
    $this->setEnvironment('production', 'live');
    $this->container->get('environment_guard.clone_marker')->update();

    // The database is cloned to a development copy.
    $this->setEnvironment('development', 'dev');
    $this->assertSame(['clone.from_elsewhere=' . Severity::Error->value], $this->cloneFindings());

    // Cron runs on the copy before anyone runs the check.
    $this->container->get('cron')->run();
    $this->assertSame(['clone.moved=' . Severity::Error->value], $this->cloneFindings());
    $all = $this->container->get('environment_guard.check_runner')->run();
    $this->assertSame(Severity::Error, CheckRunner::worst($all), 'drush environment-guard:check exits 1.');

    // Acknowledging is the way out.
    $this->container->get('environment_guard.clone_marker')->acknowledge();
    $this->assertSame(['clone.same=' . Severity::Ok->value], $this->cloneFindings());
  }

}
