<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\Core\Queue\SuspendQueueException;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Cron\CronModuleHandler;
use Drupal\environment_guard\Cron\GuardedMailgunQueueWorker;
use Drupal\environment_guard\Cron\GuardedQueueWorkerManager;
use Drupal\environment_guard\Cron\SuspendedQueueWorker;
use Drupal\environment_guard_test\Plugin\QueueWorker\MailgunStandInQueueWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests skipping cron jobs and suspending queues per environment.
 */
#[CoversClass(CronGate::class)]
#[CoversClass(CronModuleHandler::class)]
#[CoversClass(GuardedQueueWorkerManager::class)]
#[CoversClass(SuspendedQueueWorker::class)]
#[CoversClass(GuardedMailgunQueueWorker::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class CronQueueGuardTest extends EnvironmentGuardKernelTestBase {

  /**
   * Queues two items for the test worker.
   */
  private function queueItems(): void {
    $queue = $this->container->get('queue')->get('environment_guard_test_sync');
    $queue->createQueue();
    $queue->createItem(['order' => 1]);
    $queue->createItem(['order' => 2]);
  }

  /**
   * Runs cron and reports what happened.
   *
   * @return array{cron_ran: bool, processed: int, queued: int}
   *   The outcome.
   */
  private function runCron(): array {
    $state = $this->container->get('state');
    $state->delete('environment_guard_test.cron_ran');
    $this->container->get('cron')->run();
    return [
      'cron_ran' => (bool) $state->get('environment_guard_test.cron_ran', FALSE),
      'processed' => (int) $state->get('environment_guard_test.processed', 0),
      'queued' => $this->container->get('queue')->get('environment_guard_test_sync')->numberOfItems(),
    ];
  }

  /**
   * The cron service really receives the filtering module handler.
   */
  public function testWiring(): void {
    $this->assertTrue($this->container->getParameter('environment_guard.cron_guard_attached'));
    $cron = $this->container->get('cron');
    $property = new \ReflectionProperty($cron, 'moduleHandler');
    $this->assertInstanceOf(CronModuleHandler::class, $property->getValue($cron));
    $this->assertInstanceOf(GuardedQueueWorkerManager::class, $this->container->get('plugin.manager.queue_worker'));
    // Every other consumer keeps the real module handler.
    $this->assertNotSame($property->getValue($cron), $this->container->get('module_handler'));
  }

  /**
   * Nothing disabled: everything runs.
   */
  public function testNothingDisabled(): void {
    $this->queueItems();
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron());
  }

  /**
   * A disabled module's cron job is skipped; its queue still runs.
   */
  public function testSkipModule(): void {
    $this->setPolicy('development', [
      'cron' => ['disabled_modules' => ['environment_guard_test'], 'disabled_queues' => []],
    ]);
    $this->queueItems();
    $this->assertSame(['cron_ran' => FALSE, 'processed' => 2, 'queued' => 0], $this->runCron());
    $this->assertSame('environment_guard_test', $this->activity()[ActivityRecorder::CRON_SKIPPED][0]['item']);
  }

  /**
   * A suspended queue keeps its items, under cron and when run directly.
   */
  public function testSuspendQueue(): void {
    $this->setPolicy('development', [
      'cron' => ['disabled_modules' => [], 'disabled_queues' => ['environment_guard_test_*']],
    ]);
    $this->queueItems();
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 0, 'queued' => 2], $this->runCron());

    // What drush queue:run and other runners get.
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('environment_guard_test_sync');
    $this->assertInstanceOf(SuspendedQueueWorker::class, $worker);
    $this->assertSame('environment_guard_test_sync', $worker->getPluginId());
    $definition = $worker->getPluginDefinition();
    $this->assertIsArray($definition);
    $this->assertSame(5, $definition['cron']['time']);
    $suspended = NULL;
    try {
      $worker->processItem(['order' => 3]);
    }
    catch (SuspendQueueException $e) {
      $suspended = $e;
    }
    $this->assertStringContainsString('dev', $suspended->getMessage());
    $this->assertSame(0, (int) $this->container->get('state')->get('environment_guard_test.processed', 0));

    // Definitions are unchanged, so listings tell the truth.
    $this->assertArrayHasKey('cron', $this->container->get('plugin.manager.queue_worker')->getDefinition('environment_guard_test_sync'));

    // Once the policy allows it, the same items are processed.
    $this->setPolicy('development', ['cron' => ['disabled_modules' => [], 'disabled_queues' => []]]);
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron());
  }

  /**
   * A lone wildcard skips every module's cron, except the guard's own.
   */
  public function testWildcardKeepsOwnCron(): void {
    $this->setPolicy('development', ['cron' => ['disabled_modules' => ['*'], 'disabled_queues' => []]]);
    $this->container->get('keyvalue')->get('environment_guard')->delete('marker');
    $outcome = $this->runCron();
    $this->assertFalse($outcome['cron_ran']);
    $this->assertNotNull($this->container->get('environment_guard.clone_marker')->getMarker(), 'The guard\'s own cron still ran.');
    $skipped = array_column($this->activity()[ActivityRecorder::CRON_SKIPPED], 'item');
    $this->assertContains('system', $skipped);
    $this->assertNotContains('environment_guard', $skipped);
  }

  /**
   * Lockdown stops cron and queues outside core and keeps core's.
   */
  public function testLockdownKeepsCore(): void {
    $this->setUnknownEnvironment();
    $this->queueItems();
    $this->assertSame(['cron_ran' => FALSE, 'processed' => 0, 'queued' => 2], $this->runCron());
    $gate = $this->container->get('environment_guard.cron_gate');
    $this->assertFalse($gate->skipsModule('system'));
    $this->assertFalse($gate->skipsModule('user'));
    $this->assertTrue($gate->skipsModule('environment_guard_test'));
    $this->assertTrue($gate->skipsModule('not_installed'), 'Unknown modules are not assumed to be core.');
    $this->assertFalse($gate->suspendsQueue('some_core_queue', 'system'));
    $this->assertTrue($gate->suspendsQueue('environment_guard_test_sync', 'environment_guard_test'));
  }

  /**
   * Production runs every cron job and queue.
   */
  public function testProductionUntouched(): void {
    $this->setPolicy('development', ['cron' => ['disabled_modules' => ['*'], 'disabled_queues' => ['*']]]);
    $this->setEnvironment('production', 'live');
    $this->queueItems();
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron());
    $this->assertNotInstanceOf(SuspendedQueueWorker::class, $this->container->get('plugin.manager.queue_worker')->createInstance('environment_guard_test_sync'));
    $this->assertSame([], $this->activity());
  }

  /**
   * A copy holds cron and queues outside core until it is acknowledged.
   */
  public function testQuarantineAfterCopy(): void {
    // Production queued work; then the database was copied.
    $this->setEnvironment('production', 'live');
    $marker = $this->container->get('environment_guard.clone_marker');
    $marker->update();
    $this->queueItems();
    $this->setEnvironment('development', 'dev');

    $this->assertSame(['cron_ran' => FALSE, 'processed' => 0, 'queued' => 2], $this->runCron(), 'The first cron run on the copy holds it.');
    $this->assertNotNull($marker->getLastMove(), 'Cron recorded the move.');
    $gate = $this->container->get('environment_guard.cron_gate');
    $this->assertTrue($gate->isQuarantined());
    $this->assertFalse($gate->skipsModule('system'), 'Core housekeeping runs.');
    $this->assertFalse($gate->suspendsQueue('some_core_queue', 'system'));
    $this->assertSame(['cron_ran' => FALSE, 'processed' => 0, 'queued' => 2], $this->runCron(), 'Still held once the move is recorded.');
    $held = array_column($this->activity()[ActivityRecorder::QUEUE_SUSPENDED], 'item');
    $this->assertContains('environment_guard_test_sync', $held);

    $marker->acknowledge();
    $this->assertFalse($gate->isQuarantined());
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron(), 'Acknowledged: the work runs.');
  }

  /**
   * The quarantine can be turned off per environment type.
   */
  public function testQuarantineOff(): void {
    $this->setPolicy('development', ['cron' => ['quarantine_after_clone' => FALSE]]);
    $this->setEnvironment('production', 'live');
    $this->container->get('environment_guard.clone_marker')->update();
    $this->queueItems();
    $this->setEnvironment('development', 'dev');
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron());
  }

  /**
   * Production is never quarantined, wherever its database came from.
   */
  public function testNoQuarantineOnProduction(): void {
    $this->setEnvironment('staging', 'test');
    $this->container->get('environment_guard.clone_marker')->update();
    $this->setEnvironment('production', 'live');
    $this->queueItems();
    $this->assertSame(['cron_ran' => TRUE, 'processed' => 2, 'queued' => 0], $this->runCron());
    $this->assertFalse($this->container->get('environment_guard.cron_gate')->isQuarantined());
  }

  /**
   * Mailgun's send queue gets the mail policy before anything is sent.
   */
  public function testMailgunQueueIsGuarded(): void {
    $this->setPolicy('development', ['mail' => ['mode' => 'block', 'allowed_recipients' => ['*@example.com']]]);
    $queue = $this->container->get('queue')->get(GuardedMailgunQueueWorker::PLUGIN_ID);
    $queue->createQueue();
    // As Mailgun's Mail plugin queues them on production.
    $queue->createItem((object) [
      'message' => ['to' => 'customer@example.net', 'subject' => 'Receipt', 'text' => 'Thanks'],
    ]);
    $queue->createItem((object) [
      'message' => [
        'to' => 'Staff <staff@example.com>, customer@example.net',
        'bcc' => 'hidden@example.net',
        'subject' => 'Report',
        'text' => 'Numbers',
      ],
    ]);
    $queue->createItem('not a Mailgun item');
    $this->runCron();

    $sent = $this->container->get('state')->get(MailgunStandInQueueWorker::SENT, []);
    $this->assertCount(1, $sent, 'The blocked message was not sent.');
    $this->assertSame('Staff <staff@example.com>', $sent[0]['to']);
    $this->assertArrayNotHasKey('bcc', $sent[0]);
    $this->assertSame('trimmed', $sent[0]['h:X-Environment-Guard']);
    $this->assertSame(1, $queue->numberOfItems(), 'An item the guard cannot read stays queued.');
    $activity = $this->activity();
    $this->assertSame('mailgun_send_mail', $activity[ActivityRecorder::MAIL_BLOCKED][0]['item']);
    $this->assertSame('mailgun_send_mail', $activity[ActivityRecorder::MAIL_TRIMMED][0]['item']);

    // Reroute mode prefixes the subject once.
    $this->setPolicy('development', [
      'mail' => [
        'mode' => 'reroute',
        'reroute_to' => ['qa@example.test'],
        'allowed_recipients' => [],
        'subject_prefix' => '[dev] ',
      ],
    ]);
    $queue->deleteQueue();
    $queue->createItem((object) ['message' => ['to' => 'customer@example.net', 'subject' => 'Receipt']]);
    $this->container->get('state')->delete(MailgunStandInQueueWorker::SENT);
    $this->runCron();
    $sent = $this->container->get('state')->get(MailgunStandInQueueWorker::SENT, []);
    $this->assertSame('qa@example.test', $sent[0]['to']);
    $this->assertSame('[dev] Receipt', $sent[0]['subject']);
  }

}
