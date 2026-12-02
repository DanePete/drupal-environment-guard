<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\environment_guard\Activity\ActivityRecorder;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Cron\QueueHeldException;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\EventSubscriber\AdvancedQueueGuardSubscriber;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\PolicyResolver;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Tests holding Advanced Queue jobs without Advanced Queue installed.
 *
 * The job, its queue and the queue backend are stand-ins with the methods
 * Advanced Queue's classes have (Job::getQueueId(), Job::getId(),
 * Queue::getBackend(), BackendInterface::releaseJob()).
 */
#[CoversClass(AdvancedQueueGuardSubscriber::class)]
#[Group('environment_guard')]
final class AdvancedQueueGuardSubscriberTest extends UnitTestCase {

  /**
   * Job IDs the stand-in backend released.
   *
   * @var \ArrayObject<int, int|string>
   */
  private \ArrayObject $released;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->released = new \ArrayObject();
  }

  /**
   * Builds the subscriber for a policy.
   *
   * @param bool $production
   *   Whether the environment is production.
   */
  private function subscriber(bool $production = FALSE): AdvancedQueueGuardSubscriber {
    $environment = $production
      ? new Environment('live', EnvironmentType::Production, 'settings')
      : new Environment('dev', EnvironmentType::Development, 'settings');
    $row = PolicyResolver::DEFAULT_POLICY;
    $row['cron']['disabled_queues'] = ['acme_*'];
    $policies = $this->createStub(PolicyResolverInterface::class);
    $policies->method('getActivePolicy')->willReturn($production ? NULL : PolicyResolver::fromArray($environment, $row));
    $resolver = $this->createStub(EnvironmentResolverInterface::class);
    $resolver->method('getEnvironment')->willReturn($environment);
    $marker = new CloneMarker(new KeyValueMemoryFactory(), $resolver, $this->createStub(TimeInterface::class));
    $gate = new CronGate($policies, $this->createStub(ModuleExtensionList::class), $marker, $this->createStub(ModuleHandlerInterface::class), TRUE);
    $activity = new ActivityRecorder(
      $this->createStub(Connection::class),
      $this->createStub(TimeInterface::class),
      $this->createStub(LoggerInterface::class),
      $this->createStub(EventDispatcherInterface::class),
    );

    $backend = new class($this->released) {

      /**
       * Constructs the stand-in backend.
       *
       * @param \ArrayObject<int, int|string> $released
       *   Receives released job IDs.
       */
      public function __construct(private \ArrayObject $released) {}

      /**
       * Records a release.
       */
      public function releaseJob(int|string $job_id): void {
        $this->released->append($job_id);
      }

    };
    $queue = new class($backend) {

      /**
       * Constructs the stand-in queue.
       */
      public function __construct(private object $backend) {}

      /**
       * The backend.
       */
      public function getBackend(): object {
        return $this->backend;
      }

    };
    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(static fn (string $id): ?object => $id === 'acme_renewals' ? $queue : NULL);
    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('hasDefinition')->willReturnCallback(static fn (string $id): bool => $id === 'advancedqueue_queue');
    $entity_type_manager->method('getStorage')->willReturn($storage);
    return new AdvancedQueueGuardSubscriber($gate, $activity, $resolver, $entity_type_manager);
  }

  /**
   * A stand-in for Advanced Queue's JobEvent.
   */
  private function event(string $queue_id, int $job_id): object {
    $job = new class($queue_id, $job_id) {

      /**
       * Constructs the stand-in job.
       */
      public function __construct(private string $queueId, private int $id) {}

      /**
       * The queue ID.
       */
      public function getQueueId(): string {
        return $this->queueId;
      }

      /**
       * The job ID.
       */
      public function getId(): int {
        return $this->id;
      }

    };
    return new class($job) {

      /**
       * Constructs the stand-in event.
       */
      public function __construct(private object $job) {}

      /**
       * The job.
       */
      public function getJob(): object {
        return $this->job;
      }

    };
  }

  /**
   * A job in a held queue goes back to its queue and the run stops.
   */
  public function testHeldJobIsReleased(): void {
    $this->assertSame(['advancedqueue.pre_process' => ['onPreProcess', 1000]], AdvancedQueueGuardSubscriber::getSubscribedEvents());
    $thrown = NULL;
    try {
      $this->subscriber()->onPreProcess($this->event('acme_renewals', 7));
    }
    catch (QueueHeldException $e) {
      $thrown = $e;
    }
    $this->assertNotNull($thrown);
    $this->assertStringContainsString('acme_renewals', $thrown->getMessage());
    $this->assertSame([7], $this->released->getArrayCopy(), 'The claimed job is released at once.');
  }

  /**
   * Other queues, production and unrelated events are left alone.
   */
  public function testOthersRun(): void {
    $this->subscriber()->onPreProcess($this->event('newsletter', 8));
    $this->subscriber(TRUE)->onPreProcess($this->event('acme_renewals', 9));
    $this->subscriber()->onPreProcess(new \stdClass());
    $this->assertSame([], $this->released->getArrayCopy());
  }

}
