<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\environment_guard\Policy\PolicyResolverInterface;

/**
 * Counts work waiting in queues outside core.
 *
 * A database copy carries the source's queue table: order exports, CRM
 * syncs, outgoing webhooks and queued mail that production meant to send.
 * Counting through the queue factory covers every queue backend, not only
 * the database one.
 */
final class QueueCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Queues listed by name in a finding; the rest are counted.
   */
  private const LISTED = 10;

  /**
   * Constructs a QueueCheck.
   *
   * @param \Drupal\Core\Queue\QueueWorkerManagerInterface $workers
   *   The queue worker manager.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\environment_guard\Cron\CronGate $cronGate
   *   The cron gate.
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   */
  public function __construct(
    protected QueueWorkerManagerInterface $workers,
    protected QueueFactory $queueFactory,
    protected CronGate $cronGate,
    protected CloneMarker $marker,
    protected PolicyResolverInterface $policies,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'queue';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Queued work');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    if ($this->policies->getActivePolicy() === NULL) {
      return [];
    }
    $counts = [];
    foreach ($this->workers->getDefinitions() as $id => $definition) {
      $provider = is_array($definition) && is_string($definition['provider'] ?? NULL) ? $definition['provider'] : '';
      if ($this->cronGate->isCore($provider)) {
        continue;
      }
      $items = $this->queueFactory->get((string) $id)->numberOfItems();
      if ($items > 0) {
        $counts[(string) $id] = $items;
      }
    }
    if (!$counts) {
      return [
        new Finding('queue.empty', Severity::Ok, $this->t('No items wait in queues outside core')),
      ];
    }

    arsort($counts);
    $list = [];
    foreach (array_slice($counts, 0, self::LISTED, TRUE) as $id => $items) {
      $list[] = $id . ' (' . $items . ')';
    }
    if (count($counts) > self::LISTED) {
      $list[] = (string) $this->formatPlural(count($counts) - self::LISTED, '1 more queue', '@count more queues');
    }
    $args = [
      '@count' => array_sum($counts),
      '%queues' => implode(', ', $list),
    ];
    $held = $this->cronGate->isQuarantined();
    $source = $this->marker->getUnacknowledgedSourceType();
    $delete = $this->t('Review them, and delete what must not run here with <code>@command</code>.', ['@command' => 'drush queue:delete QUEUE']);

    if ($source !== NULL) {
      $title = $this->formatPlural($args['@count'], '1 item waits in queues outside core (%queues), and the database came from another environment', '@count items wait in queues outside core (%queues), and the database came from another environment', $args);
      return [
        new Finding('queue.copied', $source === EnvironmentType::Production->value ? Severity::Error : Severity::Warning, $title,
          $held
            ? $this->t('They were queued there and are held until the copy is acknowledged. @delete', ['@delete' => $delete])
            : $this->t('They were queued there and the next cron run processes them here. @delete', ['@delete' => $delete]),
        ),
      ];
    }
    return [
      new Finding('queue.items', Severity::Info,
        $this->formatPlural($args['@count'], '1 item waits in queues outside core (%queues)', '@count items wait in queues outside core (%queues)', $args),
      ),
    ];
  }

}
