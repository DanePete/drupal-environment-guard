<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Event\EnforcementEvent;
use Drupal\environment_guard\Event\EnvironmentGuardEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests counting, logging and announcing enforcement.
 */
#[CoversClass(ActivityRecorder::class)]
#[CoversClass(EnforcementEvent::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class ActivityRecorderTest extends EnvironmentGuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'environment_guard', 'environment_guard_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
  }

  /**
   * Counts add up across writes; each item is logged once per process.
   */
  public function testCountsAndLog(): void {
    $events = [];
    $this->container->get('event_dispatcher')->addListener(EnvironmentGuardEvents::ENFORCED, function (EnforcementEvent $event) use (&$events): void {
      $events[] = $event->category . '|' . $event->item . '|' . $event->environment->name;
    });
    $recorder = $this->container->get('environment_guard.activity');
    $environment = new Environment('dev', EnvironmentType::Development, 'settings');
    for ($i = 0; $i < 3; $i++) {
      $recorder->record(ActivityRecorder::HTTP_BLOCKED, 'erp.example.com', $environment, 'Blocked @item on @environment.');
    }
    $recorder->destruct();
    $recorder->record(ActivityRecorder::HTTP_BLOCKED, 'erp.example.com', $environment, 'Blocked @item on @environment.');
    $recorder->record(ActivityRecorder::WEBHOOK_REFUSED, 'commerce_payment.notify', $environment, 'Refused @item on @environment.');

    $activity = $recorder->getActivity();
    $this->assertSame(4, $activity[ActivityRecorder::HTTP_BLOCKED][0]['count']);
    $this->assertSame(1, $activity[ActivityRecorder::WEBHOOK_REFUSED][0]['count']);
    $this->assertCount(5, $events);
    $this->assertSame('http_blocked|erp.example.com|dev', $events[0]);

    $logged = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'environment_guard')
      ->execute()
      ?->fetchAll() ?? [];
    $this->assertCount(2, $logged, 'One log entry per distinct item.');
  }

  /**
   * Distinct items are capped, so user-supplied hosts cannot grow the table.
   */
  public function testCap(): void {
    $recorder = $this->container->get('environment_guard.activity');
    $environment = new Environment('dev', EnvironmentType::Development, 'settings');
    for ($i = 0; $i < ActivityRecorder::MAX_ITEMS + 25; $i++) {
      $recorder->record(ActivityRecorder::HTTP_BLOCKED, "host$i.example.com", $environment, 'x');
    }
    $rows = $recorder->getActivity()[ActivityRecorder::HTTP_BLOCKED];
    $this->assertCount(ActivityRecorder::MAX_ITEMS + 1, $rows);
    $this->assertSame(25, array_column($rows, 'count', 'item')[ActivityRecorder::OTHER] ?? NULL);

    // Known items keep counting after the cap; new ones fold into "(other)".
    $recorder->record(ActivityRecorder::HTTP_BLOCKED, 'host0.example.com', $environment, 'x');
    $recorder->record(ActivityRecorder::HTTP_BLOCKED, 'brand-new.example.com', $environment, 'x');
    $rows = array_column($recorder->getActivity()[ActivityRecorder::HTTP_BLOCKED], 'count', 'item');
    $this->assertSame(2, $rows['host0.example.com']);
    $this->assertSame(26, $rows[ActivityRecorder::OTHER]);
    $this->assertArrayNotHasKey('brand-new.example.com', $rows);

    $recorder->reset();
    $this->assertSame([], $recorder->getActivity());
  }

  /**
   * Long items are cut to the column size.
   */
  public function testLongItem(): void {
    $recorder = $this->container->get('environment_guard.activity');
    $recorder->record(ActivityRecorder::HTTP_BLOCKED, str_repeat('a', 300) . '.example.com', new Environment('dev', EnvironmentType::Development, 'settings'), 'x');
    $this->assertSame(255, mb_strlen($recorder->getActivity()[ActivityRecorder::HTTP_BLOCKED][0]['item']));
  }

}
