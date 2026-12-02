<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\CloneCheck;
use Drupal\environment_guard\Check\ConfigCredentialsCheck;
use Drupal\environment_guard\Check\EnvironmentCheck;
use Drupal\environment_guard\Check\EnvironmentIndicatorCheck;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\IntegrationCheck;
use Drupal\environment_guard\Check\PolicyCheck;
use Drupal\environment_guard\Check\QueueCheck;
use Drupal\environment_guard\Config\ConfigCredentialScan;
use Drupal\environment_guard\Hook\RequirementsHooks;
use Drupal\environment_guard\Marker\CloneMarker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// cspell:ignore enviroment prodution
/**
 * Tests the post-clone check and the status report entry.
 */
#[CoversClass(CheckRunner::class)]
#[CoversClass(EnvironmentCheck::class)]
#[CoversClass(CloneCheck::class)]
#[CoversClass(PolicyCheck::class)]
#[CoversClass(QueueCheck::class)]
#[CoversClass(ConfigCredentialsCheck::class)]
#[CoversClass(ConfigCredentialScan::class)]
#[CoversClass(EnvironmentIndicatorCheck::class)]
#[CoversClass(IntegrationCheck::class)]
#[CoversClass(CloneMarker::class)]
#[CoversClass(RequirementsHooks::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class ChecksTest extends EnvironmentGuardKernelTestBase {

  /**
   * Runs every check.
   *
   * @return array<string, array{id: string, check: string, severity: string, title: string, description: string}>
   *   Findings keyed by ID (the last one wins for repeated IDs).
   */
  private function findings(): array {
    $this->resetGuard();
    $findings = [];
    foreach ($this->container->get('environment_guard.check_runner')->run() as $finding) {
      $findings[$finding->id] = $finding->toArray();
    }
    return $findings;
  }

  /**
   * An unknown environment is a danger and says how to fix it.
   */
  public function testLockdown(): void {
    $this->setUnknownEnvironment();
    $findings = $this->findings();
    $this->assertSame('error', $findings['environment.lockdown']['severity']);
    $this->assertStringContainsString("\$settings['environment_guard']['environment'] = 'live';", $findings['environment.lockdown']['description']);
    $this->assertStringContainsString('Lockdown policy', $findings['policy.summary']['title']);
    $this->assertSame('info', $findings['http.allowlist_empty']['severity'], 'An empty allowlist is expected under lockdown.');

    // With core's cron service in place, cron jobs are suspended as well,
    // and both the finding and the install message say so.
    $this->assertStringContainsString('cron jobs and queues outside core are suspended', $findings['environment.lockdown']['description']);
    $this->assertStringContainsString('its cron jobs, queues and mail are held', $findings['environment.cli_unidentified']['description']);
    $this->container->get('module_handler')->loadInclude('environment_guard', 'install');
    $messenger = $this->container->get('messenger');
    $messenger->deleteAll();
    environment_guard_install(FALSE);
    $warnings = array_map('strval', $messenger->messagesByType('warning'));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('cron jobs and queues outside core are suspended and payment gateways are disabled', $warnings[0]);
    $this->assertStringNotContainsString('cannot be filtered', $warnings[0]);
  }

  /**
   * A detected environment is reported with its source.
   */
  public function testDetected(): void {
    $this->setGuardSettings([], ['PANTHEON_ENVIRONMENT' => 'test']);
    $findings = $this->findings();
    $this->assertSame('ok', $findings['environment.detected']['severity']);
    $this->assertSame('Staging environment test, identified by Pantheon (PANTHEON_ENVIRONMENT)', $findings['environment.detected']['title']);
  }

  /**
   * A production claim on a non-production platform is a danger.
   */
  public function testOverruledAndDisagreement(): void {
    $this->setGuardSettings(['environment' => 'live'], ['IS_DDEV_PROJECT' => 'true']);
    $findings = $this->findings();
    $this->assertSame('error', $findings['environment.production_overruled']['severity']);
    $this->assertStringContainsString('settings.php says this is production, but DDEV says Local', $findings['environment.production_overruled']['title']);
    $this->assertArrayNotHasKey('environment.disagreement', $findings, 'The overruled claim is not reported twice.');

    $this->setGuardSettings(['environment' => 'dev'], ['PANTHEON_ENVIRONMENT' => 'live']);
    $findings = $this->findings();
    $this->assertSame('warning', $findings['environment.disagreement']['severity']);
    $this->assertStringContainsString('Pantheon reports live (Production)', $findings['environment.disagreement']['title']);
  }

  /**
   * Mistakes in settings.php are pointed out.
   */
  public function testSettingsMistakes(): void {
    $this->setGuardSettings([
      'environment' => 'blue',
      'type' => 'prodution',
      'fallback' => 'maybe',
      'enviroment' => 'live',
    ], ['PANTHEON_ENVIRONMENT' => 'dev']);
    $findings = $this->findings();
    $this->assertSame('warning', $findings['environment.settings_unknown_keys']['severity']);
    $this->assertStringContainsString('enviroment', $findings['environment.settings_unknown_keys']['title']);
    $this->assertArrayHasKey('environment.settings_invalid_type', $findings);
    $this->assertArrayHasKey('environment.settings_invalid_fallback', $findings);
    $this->assertArrayHasKey('environment.unrecognized_name', $findings);

    // Applied, a production fallback leaves this very copy unguarded.
    $this->setGuardSettings(['fallback' => 'production']);
    $findings = $this->findings();
    $this->assertSame('error', $findings['environment.fallback_production']['severity']);
    $this->assertSame('ok', $findings['policy.production']['severity']);

    // Configured but not needed here, it is a warning about other copies.
    $this->setGuardSettings(['fallback' => 'production', 'environment' => 'dev']);
    $this->assertSame('warning', $this->findings()['environment.fallback_production']['severity']);
  }

  /**
   * Force cannot make a hosting platform's copy production.
   */
  public function testForceAgainstPlatform(): void {
    $this->setGuardSettings(['environment' => 'live', 'force' => TRUE], ['PANTHEON_ENVIRONMENT' => 'dev']);
    $finding = $this->findings()['environment.production_overruled'];
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('only lets settings.php win over a local tool', $finding['description']);
  }

  /**
   * In lockdown, Drush says why the command line may not see the variable.
   */
  public function testCommandLineLockdown(): void {
    $this->setUnknownEnvironment();
    $finding = $this->findings()['environment.cli_unidentified'];
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('PHP-FPM pool', $finding['description']);

    // The web server's view of the same environment has no such finding.
    $check = new EnvironmentCheck($this->container->get('environment_guard.environment_resolver'), $this->container->get('environment_guard.cron_gate'), 'fpm-fcgi');
    $ids = array_map(static fn (Finding $f): string => $f->id, $check->run());
    $this->assertContains('environment.lockdown', $ids);
    $this->assertNotContains('environment.cli_unidentified', $ids);
  }

  /**
   * Work queued on the source is counted, loudest for a copy of production.
   */
  public function testQueuedWork(): void {
    $this->assertSame('ok', $this->findings()['queue.empty']['severity']);
    $queue = $this->container->get('queue')->get('environment_guard_test_sync');
    $queue->createItem(['order' => 1]);
    $queue->createItem(['order' => 2]);
    $finding = $this->findings()['queue.items'];
    $this->assertSame('info', $finding['severity']);
    $this->assertSame('2 items wait in queues outside core (environment_guard_test_sync (2))', $finding['title']);

    $marker = $this->container->get('environment_guard.clone_marker');
    $this->setEnvironment('production', 'live');
    $this->assertArrayNotHasKey('queue.items', $this->findings(), 'Production is not checked.');
    $marker->update();
    $this->setEnvironment('development', 'dev');
    $finding = $this->findings()['queue.copied'];
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('held until the copy is acknowledged', $finding['description']);
    $this->assertStringContainsString('drush queue:delete', $finding['description']);

    $marker->update();
    $marker->acknowledge();
    $this->assertSame('info', $this->findings()['queue.items']['severity']);
  }

  /**
   * Weak policies are called out; production enforces nothing.
   */
  public function testPolicyFindings(): void {
    $this->setPolicy('development', [
      'mail' => ['mode' => 'allow'],
      'http' => ['mode' => 'allow'],
      'payment' => ['mode' => 'allow'],
    ]);
    $findings = $this->findings();
    $this->assertSame('warning', $findings['mail.allowed']['severity']);
    $this->assertSame('warning', $findings['http.allowed']['severity']);
    $this->assertSame('warning', $findings['payment.allowed']['severity']);
    $this->assertSame('Development policy for dev: mail sent as addressed; all outbound hosts allowed; all cron jobs and queues run; payment gateways unchanged; 1 webhook route pattern refused.', $findings['policy.summary']['title']);

    $this->setPolicy('development', [
      'mail' => ['mode' => 'reroute', 'reroute_to' => ['qa@example.test', 'dev@example.test']],
      'http' => ['mode' => 'denylist', 'denied_hosts' => []],
      'cron' => ['disabled_modules' => ['acme_erp'], 'disabled_queues' => ['acme_*']],
    ]);
    $findings = $this->findings();
    $this->assertSame('warning', $findings['http.denylist_empty']['severity']);
    $this->assertStringContainsString('mail rerouted to 2 addresses', $findings['policy.summary']['title']);
    $this->assertStringContainsString('cron jobs of acme_erp skipped; queues acme_* suspended', $findings['policy.summary']['title']);

  }

  /**
   * A host pattern the guard cannot use is reported, not passed over.
   *
   * The settings form refuses such a pattern, but settings.php, an edited
   * export or drush config:set can put one in. A refused host written as a
   * URL or with a port matches nothing, so the system it names can be
   * called while the report counts it among the refused patterns.
   */
  public function testUnusableHostPatterns(): void {
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['http'] = [
      'mode' => 'denylist',
      'allowed_hosts' => [],
      'denied_hosts' => ['https://erp.example.com/api', 'crm.example.com', 'pay.example.com:8443'],
    ];
    $findings = $this->findings();
    $policy = $this->container->get('environment_guard.policy_resolver')->getActivePolicy();
    $this->assertNotNull($policy);
    $this->assertTrue($policy->http->allows('erp.example.com'), 'The host the first pattern names is not refused.');
    $this->assertFalse($policy->http->allows('crm.example.com'));
    $this->assertArrayHasKey('http.denied_hosts_unusable', $findings);
    $this->assertSame('error', $findings['http.denied_hosts_unusable']['severity']);
    $this->assertStringContainsString('2 refused host patterns', $findings['http.denied_hosts_unusable']['title']);
    $this->assertStringContainsString('https://erp.example.com/api', $findings['http.denied_hosts_unusable']['description']);
    $this->assertStringContainsString('pay.example.com:8443', $findings['http.denied_hosts_unusable']['description']);
    $this->assertStringContainsString('1 outbound host pattern refused', $findings['policy.summary']['title'], 'Only the pattern in force is counted.');
    $this->assertArrayNotHasKey('http.allowed_hosts_unusable', $findings);

    // A lone unusable pattern: nothing is refused at all.
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['http']['denied_hosts'] = ['https://erp.example.com/api'];
    $findings = $this->findings();
    $this->assertSame('error', $findings['http.denied_hosts_unusable']['severity']);
    $this->assertSame('warning', $findings['http.denylist_empty']['severity']);

    // An allowed host the guard cannot use is refused like any other host:
    // the safe direction, and worth a warning because a call will fail.
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['http'] = [
      'mode' => 'allowlist',
      'allowed_hosts' => ['api.example.test', 'http://search.example.test:8983'],
      'denied_hosts' => [],
    ];
    $findings = $this->findings();
    $this->assertSame('warning', $findings['http.allowed_hosts_unusable']['severity']);
    $this->assertStringContainsString('http://search.example.test:8983', $findings['http.allowed_hosts_unusable']['description']);
    $this->assertStringContainsString('only 1 outbound host pattern allowed', $findings['policy.summary']['title']);
    $this->assertArrayNotHasKey('http.denied_hosts_unusable', $findings);

    // With filtering switched off, or on production, there is nothing to say.
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['http']['mode'] = 'allow';
    $findings = $this->findings();
    $this->assertArrayNotHasKey('http.allowed_hosts_unusable', $findings);
    $this->assertArrayNotHasKey('http.denied_hosts_unusable', $findings);
    unset($GLOBALS['config']['environment_guard.settings']);

    // The lockdown's own allowed hosts come from settings.php.
    $this->setGuardSettings(['lockdown_allowed_hosts' => ['api.example.test', 'https://api.example.test/v2']]);
    $findings = $this->findings();
    $this->assertSame('warning', $findings['http.allowed_hosts_unusable']['severity']);
    $this->assertStringContainsString('lockdown_allowed_hosts', $findings['http.allowed_hosts_unusable']['description']);
  }

  /**
   * Reroute with no address is a danger, however it was configured.
   */
  public function testRerouteWithoutAddress(): void {
    // Validation refuses to save this, but settings.php can override it in.
    $GLOBALS['config']['environment_guard.settings']['policies']['development']['mail']['mode'] = 'reroute';
    $findings = $this->findings();
    unset($GLOBALS['config']['environment_guard.settings']);
    $this->assertSame('error', $findings['mail.reroute_without_address']['severity']);
    $this->assertStringContainsString('mail blocked', $findings['policy.summary']['title']);
  }

  /**
   * A database last used elsewhere is noticed and remembered until handled.
   */
  public function testCloneDetection(): void {
    $marker = $this->container->get('environment_guard.clone_marker');
    $this->setEnvironment('production', 'live');
    $marker->update();
    $this->assertSame('ok', $this->findings()['clone.same']['severity']);

    // The database is copied to a development environment.
    $this->setEnvironment('development', 'dev');
    $this->assertTrue($marker->isFromElsewhere());
    $finding = $this->findings()['clone.from_elsewhere'];
    $this->assertSame('error', $finding['severity'], 'A production database outside production is a danger.');
    $this->assertSame('This database was last used on live (Production) and is now on dev', $finding['title']);

    // Cron records the move; a copy of production stays a danger until it
    // is acknowledged.
    $this->container->get('cron')->run();
    $this->assertFalse($marker->isFromElsewhere());
    $this->assertSame([
      'from_name' => 'live',
      'from_type' => 'production',
      'to_name' => 'dev',
      'to_type' => 'development',
    ], array_intersect_key($marker->getLastMove() ?? [], array_flip(['from_name', 'from_type', 'to_name', 'to_type'])));
    $finding = $this->findings()['clone.moved'];
    $this->assertSame('error', $finding['severity']);
    $this->assertStringContainsString('held until this is acknowledged', $finding['description']);

    $marker->acknowledge();
    $this->assertArrayHasKey('clone.same', $this->findings());

    // A copy between two non-production environments is only a warning,
    // before cron and after it.
    $this->setEnvironment('staging', 'test');
    $this->assertSame('warning', $this->findings()['clone.from_elsewhere']['severity']);
    $marker->update();
    $this->assertSame('warning', $this->findings()['clone.moved']['severity']);
    $marker->acknowledge();

    // Without the quarantine, the advice says the work runs.
    $this->setPolicy('development', ['cron' => ['quarantine_after_clone' => FALSE]]);
    $this->setEnvironment('development', 'dev');
    $this->assertStringContainsString('run as usual', $this->findings()['clone.from_elsewhere']['description']);

    $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->deleteAll();
    $this->assertSame('info', $this->findings()['clone.unrecorded']['severity']);
  }

  /**
   * Credentials in configuration, and the scan cache.
   */
  public function testCredentials(): void {
    $this->assertSame('ok', $this->findings()['credentials.none']['severity']);

    $this->config('environment_guard_test.credentials')
      ->set('api_key', 'sk_live_AcmeMadeUpKey0123456789')
      ->set('nested', ['token' => 'SG.' . str_repeat('a', 22) . '.' . str_repeat('b', 43)])
      ->save();
    $findings = $this->findings();
    $this->assertSame('error', $findings['credentials.live']['severity'], 'The cache was invalidated by the save.');
    $this->assertStringContainsString('environment_guard_test.credentials at api_key', $findings['credentials.live']['title']);
    $this->assertSame('warning', $findings['credentials.in_config']['severity']);
    $this->assertStringContainsString('nested.token', $findings['credentials.in_config']['title']);
    $this->assertStringNotContainsString('AcmeMadeUpKey', serialize($findings));

    // On production a live key is expected, but still not in configuration.
    $this->setEnvironment('production', 'live');
    $findings = $this->findings();
    $this->assertArrayNotHasKey('credentials.live', $findings);
    $titles = [];
    foreach ($this->container->get('environment_guard.check.credentials')->run() as $finding) {
      $titles[] = $finding->toArray()['title'];
    }
    $this->assertCount(2, $titles);
    $this->assertStringContainsString('Stripe-style live secret key', $titles[0]);
  }

  /**
   * The scan result is cached per environment and refreshed by changes.
   */
  public function testScanCache(): void {
    $scan = $this->container->get('environment_guard.credential_scan');
    $first = $scan->scan();
    $this->assertGreaterThan(0, $first['scanned']);
    $this->assertSame([], $first['live']);

    // Written behind the config API's back, so no event fires: the cached
    // result is returned until a fresh scan is asked for.
    $this->container->get('config.storage')->write('environment_guard_test.credentials', [
      'api_key' => 'rk_live_AcmeMadeUpKey0123456789',
      'nested' => ['token' => ''],
    ]);
    $this->assertSame([], $this->container->get('environment_guard.credential_scan')->scan()['live']);
    $this->assertCount(1, $scan->scan(TRUE)['live']);

    // Results cached for one environment are not used on another.
    $this->container->get('config.storage')->write('environment_guard_test.credentials', [
      'api_key' => '',
      'nested' => ['token' => ''],
    ]);
    $this->setEnvironment('staging', 'test');
    $this->assertSame([], $scan->scan()['live']);
  }

  /**
   * The environment indicator label is compared, never changed.
   */
  public function testEnvironmentIndicator(): void {
    $this->assertArrayNotHasKey('environment_indicator.disagrees', $this->findings());
    $GLOBALS['config']['environment_indicator.indicator']['name'] = 'Production';
    $findings = $this->findings();
    $this->assertSame('warning', $findings['environment_indicator.disagrees']['severity']);
    $this->assertSame('The environment indicator says Production, but this is a Development environment', $findings['environment_indicator.disagrees']['title']);

    $GLOBALS['config']['environment_indicator.indicator']['name'] = 'Dev';
    $this->assertSame('ok', $this->findings()['environment_indicator.agrees']['severity']);
    unset($GLOBALS['config']['environment_indicator.indicator']);
  }

  /**
   * The status report shows the environment and the worst findings.
   */
  public function testRequirements(): void {
    $this->setUnknownEnvironment();
    $hooks = $this->container->get(RequirementsHooks::class);
    $this->assertInstanceOf(RequirementsHooks::class, $hooks);
    $requirement = $hooks->runtimeRequirements()['environment_guard'];
    $this->assertSame('Unknown environment: lockdown policy in force', (string) $requirement['value']);
    $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
    $rendered = (string) $this->container->get('renderer')->renderInIsolation($requirement['description']);
    $this->assertStringContainsString('Danger: The environment could not be determined', $rendered);
    $this->assertStringContainsString('Danger: The command line cannot tell which environment this is', $rendered, 'drush core:requirements says why.');
    $this->assertStringContainsString('/admin/reports/environment-guard', $rendered);

    $this->setEnvironment('production', 'live');
    $requirement = $hooks->runtimeRequirements()['environment_guard'];
    $this->assertSame('Production environment <em class="placeholder">live</em>', (string) $requirement['value']);
    $this->assertSame(RequirementSeverity::OK, $requirement['severity']);
  }

  /**
   * Coverage gaps are reported for what is installed.
   */
  public function testIntegration(): void {
    $this->assertArrayNotHasKey('integration.cron_not_attached', $this->findings());
    $check = new IntegrationCheck($this->container->get('module_handler'), $this->container->get('environment_guard.policy_resolver'), FALSE);
    $this->setPolicy('development', ['cron' => ['disabled_modules' => ['acme_erp'], 'disabled_queues' => []]]);
    $findings = array_map(static fn (Finding $f): string => $f->severity->value, array_column(array_map(static fn (Finding $f): array => [
      'id' => $f->id,
      'f' => $f,
    ], $check->run()), 'f', 'id'));
    $this->assertSame(['integration.cron_not_attached' => 'error'], $findings);
  }

}
