<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\environment_guard\Check\CloneCheck;
use Drupal\environment_guard\Check\EnvironmentCheck;
use Drupal\environment_guard\Check\IntegrationCheck;
use Drupal\environment_guard\Check\PolicyCheck;
use Drupal\environment_guard\Check\Severity;
use Drupal\environment_guard\Controller\ReportController;
use Drupal\environment_guard\Cron\CronGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests a site whose cron service does not take the filtering module handler.
 *
 * Another module can swap the cron service after Environment Guard altered
 * it. The hold on cron jobs after a database copy then cannot work, and the
 * check must say so loudly enough to be seen: the shipped policy lists no
 * module, so the hold is the only cron protection a default site has.
 */
#[CoversClass(IntegrationCheck::class)]
#[CoversClass(CloneCheck::class)]
#[CoversClass(EnvironmentCheck::class)]
#[CoversClass(PolicyCheck::class)]
#[CoversClass(ReportController::class)]
#[CoversClass(CronGate::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class CronGuardNotAttachedTest extends EnvironmentGuardKernelTestBase implements ServiceModifierInterface {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    // What a module that replaces the cron service leaves behind: cron holds
    // the real module handler again, and the guard knows it is not attached.
    $container->getDefinition('cron')->replaceArgument(0, new Reference('module_handler'));
    $container->setParameter('environment_guard.cron_guard_attached', FALSE);
  }

  /**
   * The check does not stay quiet about a hold that is not in force.
   */
  public function testHoldAfterCopyIsReportedAsMissing(): void {
    // Production recorded itself; then the database was copied.
    $this->setEnvironment('production', 'live');
    $this->container->get('environment_guard.clone_marker')->update();
    $this->setEnvironment('development', 'dev');
    $this->assertTrue($this->container->get('environment_guard.cron_gate')->isQuarantined(), 'The copy is held, as far as the guard knows.');

    $state = $this->container->get('state');
    $this->container->get('cron')->run();
    $this->assertTrue((bool) $state->get('environment_guard_test.cron_ran', FALSE), 'The cron job outside core ran all the same.');

    $severities = [];
    foreach ($this->container->get('environment_guard.check_runner')->run() as $finding) {
      $severities[$finding->id] = $finding->severity;
    }
    $this->assertArrayHasKey('integration.cron_not_attached', $severities);
    $this->assertGreaterThanOrEqual(
      Severity::Warning->weight(),
      $severities['integration.cron_not_attached']->weight(),
      'With the hold after a copy switched on, a cron service that cannot be filtered is at least a warning.',
    );

    // With the hold switched off and no module listed, nothing depends on
    // the filter, and the finding is a note.
    $this->setPolicy('development', ['cron' => ['quarantine_after_clone' => FALSE]]);
    foreach ($this->container->get('environment_guard.check.integration')->run() as $finding) {
      $this->assertSame(Severity::Info, $finding->severity, $finding->id);
    }
  }

  /**
   * Nothing on the report says cron jobs are held when they are not.
   *
   * Queues are still held, because queue workers are stood in for one by
   * one. The clone finding, the policy summary and the policy table have to
   * say that much and no more.
   */
  public function testReportSaysWhatIsHeld(): void {
    $this->setEnvironment('production', 'live');
    $this->container->get('environment_guard.clone_marker')->update();
    $this->setEnvironment('development', 'dev');
    $gate = $this->container->get('environment_guard.cron_gate');
    $this->assertTrue($gate->isQuarantined());
    $this->assertFalse($gate->filtersCronJobs());
    $this->assertTrue($gate->suspendsQueue('environment_guard_test_sync', 'environment_guard_test'), 'Queues are held all the same.');

    $findings = $this->findingTexts();
    $clone = $findings['clone.from_elsewhere']['description'];
    $this->assertStringNotContainsString('Cron jobs and queues outside core are held', $clone);
    $this->assertStringContainsString('Queues outside core are held until this is acknowledged; cron jobs are not', $clone);
    $summary = $findings['policy.summary']['title'];
    $this->assertStringNotContainsString('cron jobs and queues outside core held', $summary);
    $this->assertStringContainsString('queues outside core held until the database move is acknowledged; cron jobs run, because the cron runner on this site cannot be filtered', $summary);

    $table = $this->policyTable();
    $this->assertStringNotContainsString('Modules outside core held', $table);
    $this->assertStringContainsString('All run: the cron runner on this site cannot be filtered', $table);
    $this->assertStringContainsString('Queues outside core held until the database move is acknowledged', $table);

    // A listed module is not skipped either, and a listed queue still is.
    // Acknowledged the way the form does it: record the move, then clear it.
    $this->container->get('environment_guard.clone_marker')->update();
    $this->container->get('environment_guard.clone_marker')->acknowledge();
    $this->assertFalse($gate->isQuarantined());
    $this->setPolicy('development', ['cron' => ['disabled_modules' => ['acme_erp'], 'disabled_queues' => ['acme_sync']]]);
    $summary = $this->findingTexts()['policy.summary']['title'];
    $this->assertStringNotContainsString('cron jobs of acme_erp skipped', $summary);
    $this->assertStringContainsString('queues acme_sync suspended; cron jobs run, because the cron runner on this site cannot be filtered', $summary);
    $table = $this->policyTable();
    $this->assertStringNotContainsString('Listed modules skipped', $table);
    $this->assertStringContainsString('All run: the cron runner on this site cannot be filtered', $table);
    $this->assertStringContainsString('Listed queues suspended', $table);

    // With nothing to skip or hold, there is nothing to qualify.
    $this->setPolicy('development', ['cron' => ['disabled_modules' => [], 'disabled_queues' => []]]);
    $this->assertStringContainsString('all cron jobs and queues run;', $this->findingTexts()['policy.summary']['title']);
    $this->assertStringNotContainsString('cannot be filtered', $this->policyTable());

    // In lockdown the same holds: queues are suspended, cron jobs are not.
    $this->setUnknownEnvironment();
    $summary = $this->findingTexts()['policy.summary']['title'];
    $this->assertStringNotContainsString('cron jobs and queues outside core suspended', $summary);
    $this->assertStringContainsString('queues outside core suspended; cron jobs run, because the cron runner on this site cannot be filtered', $summary);
    $table = $this->policyTable();
    $this->assertStringNotContainsString('Modules outside core skipped', $table);
    $this->assertStringContainsString('Queues outside core suspended', $table);
  }

  /**
   * The lockdown texts do not say cron jobs are suspended when they run.
   */
  public function testLockdownSaysWhatIsSuspended(): void {
    $this->setUnknownEnvironment();
    $this->assertFalse($this->container->get('environment_guard.cron_gate')->filtersCronJobs());
    $findings = $this->findingTexts();

    $lockdown = $findings['environment.lockdown']['description'];
    $this->assertStringNotContainsString('cron jobs and queues outside core are suspended', $lockdown);
    $this->assertStringContainsString('queues outside core are suspended, payment gateways are disabled', $lockdown);
    $this->assertStringContainsString('Cron jobs still run, because the cron runner on this site cannot be filtered.', $lockdown);

    // Kernel tests run on the command line, so this finding is present.
    $command_line = $findings['environment.cli_unidentified']['description'];
    $this->assertStringNotContainsString('its cron jobs, queues and mail are held', $command_line);
    $this->assertStringContainsString('its queues and mail are held', $command_line);

    // The message shown when the module is installed says the same.
    $this->container->get('module_handler')->loadInclude('environment_guard', 'install');
    $messenger = $this->container->get('messenger');
    $messenger->deleteAll();
    environment_guard_install(FALSE);
    $warnings = array_map('strval', $messenger->messagesByType('warning'));
    $this->assertCount(1, $warnings);
    $this->assertStringNotContainsString('cron jobs and queues outside core are suspended', $warnings[0]);
    $this->assertStringContainsString('queues outside core are suspended and payment gateways are disabled', $warnings[0]);
    $this->assertStringContainsString('Cron jobs still run, because the cron runner on this site cannot be filtered.', $warnings[0]);
  }

  /**
   * Ultimate Cron runs the jobs itself, so the same is true beside it.
   */
  public function testUltimateCronCountsAsUnfiltered(): void {
    $installed = $this->createStub(ModuleHandlerInterface::class);
    $installed->method('moduleExists')->willReturnCallback(static fn (string $module): bool => $module === 'ultimate_cron');
    $absent = $this->createStub(ModuleHandlerInterface::class);
    $absent->method('moduleExists')->willReturn(FALSE);
    $gate = fn (ModuleHandlerInterface $modules, bool $attached): CronGate => new CronGate(
      $this->container->get('environment_guard.policy_resolver'),
      $this->container->get('extension.list.module'),
      $this->container->get('environment_guard.clone_marker'),
      $modules,
      $attached,
    );
    $this->assertTrue($gate($absent, TRUE)->filtersCronJobs());
    $this->assertFalse($gate($absent, FALSE)->filtersCronJobs());
    $this->assertFalse($gate($installed, TRUE)->filtersCronJobs());

    $this->setEnvironment('production', 'live');
    $this->container->get('environment_guard.clone_marker')->update();
    $this->setEnvironment('development', 'dev');
    $check = fn (CronGate $gate): string => (string) (new CloneCheck(
      $this->container->get('environment_guard.clone_marker'),
      $this->container->get('environment_guard.environment_resolver'),
      $this->container->get('date.formatter'),
      $gate,
    ))->run()[0]->description;
    $this->assertStringContainsString('cron jobs are not', $check($gate($installed, TRUE)));
    $this->assertStringContainsString('Cron jobs and queues outside core are held until this is acknowledged', $check($gate($absent, TRUE)));
  }

  /**
   * Runs every check.
   *
   * @return array<string, array{id: string, check: string, severity: string, title: string, description: string}>
   *   Findings as plain text, keyed by ID.
   */
  private function findingTexts(): array {
    $this->resetGuard();
    $findings = [];
    foreach ($this->container->get('environment_guard.check_runner')->run() as $finding) {
      $findings[$finding->id] = $finding->toArray();
    }
    return $findings;
  }

  /**
   * Renders the report's "Policy in force" table as text.
   */
  private function policyTable(): string {
    $this->resetGuard();
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(ReportController::class);
    $build = $controller->report()['policy'];
    $this->assertIsArray($build);
    $text = strip_tags((string) $this->container->get('renderer')->renderInIsolation($build));
    return trim((string) preg_replace('/\s+/', ' ', $text));
  }

}
