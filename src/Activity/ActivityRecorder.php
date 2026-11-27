<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Activity;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Event\EnforcementEvent;
use Drupal\environment_guard\Event\EnvironmentGuardEvents;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Counts and logs what the guard did, so its effect can be seen.
 *
 * Counts are buffered in memory and written once at the end of the request
 * with atomic increments, so a busy development site costs one query per
 * distinct item rather than one per event. Each distinct item is logged once
 * per process to keep a polling integration from flooding the log. Only
 * non-production environments ever record anything.
 */
final class ActivityRecorder implements DestructableInterface {

  public const MAIL_REROUTED = 'mail_rerouted';
  public const MAIL_TRIMMED = 'mail_trimmed';
  public const MAIL_BLOCKED = 'mail_blocked';
  public const HTTP_BLOCKED = 'http_blocked';
  public const CRON_SKIPPED = 'cron_skipped';
  public const QUEUE_SUSPENDED = 'queue_suspended';
  public const WEBHOOK_REFUSED = 'webhook_refused';

  /**
   * The table.
   */
  public const TABLE = 'environment_guard_activity';

  /**
   * Distinct items kept per category; later ones are folded into "(other)".
   *
   * Hosts can come from user input (a link checker, an oEmbed URL), so the
   * table must not grow with whatever is typed into the site.
   */
  public const MAX_ITEMS = 100;

  /**
   * The item that collects everything past MAX_ITEMS.
   */
  public const OTHER = '(other)';

  /**
   * Pending increments: [category][item] = count.
   *
   * @var array<string, array<string, int>>
   */
  private array $pending = [];

  /**
   * Items already logged in this process: ["category:item"] = TRUE.
   *
   * @var array<string, true>
   */
  private array $logged = [];

  /**
   * Constructs an ActivityRecorder.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The environment_guard logger channel.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
    protected EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Records one enforcement.
   *
   * @param string $category
   *   One of the class constants.
   * @param string $item
   *   What was affected. Must not contain personal data.
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment in force.
   * @param string $message
   *   A log message with placeholders. @environment and @item are added.
   * @param array<string, string|int> $context
   *   Extra placeholders.
   */
  public function record(string $category, string $item, Environment $environment, string $message, array $context = []): void {
    $item = mb_substr($item, 0, 255);
    $this->pending[$category][$item] = ($this->pending[$category][$item] ?? 0) + 1;

    $key = $category . ':' . $item;
    if (!isset($this->logged[$key])) {
      $this->logged[$key] = TRUE;
      $this->logger->notice($message, $context + [
        '@item' => $item,
        '@environment' => $environment->name,
      ]);
    }
    $this->eventDispatcher->dispatch(new EnforcementEvent($category, $item, $environment), EnvironmentGuardEvents::ENFORCED);
  }

  /**
   * Returns the recorded activity.
   *
   * @return array<string, list<array{item: string, count: int, last: int}>>
   *   Rows keyed by category, most frequent first.
   */
  public function getActivity(): array {
    $this->destruct();
    $activity = [];
    $result = $this->database->select(self::TABLE, 'a')
      ->fields('a', ['category', 'item', 'hits', 'last_seen'])
      ->orderBy('hits', 'DESC')
      ->orderBy('item')
      ->execute();
    if ($result) {
      foreach ($result as $row) {
        $activity[(string) $row->category][] = [
          'item' => (string) $row->item,
          'count' => (int) $row->hits,
          'last' => (int) $row->last_seen,
        ];
      }
    }
    return $activity;
  }

  /**
   * Deletes all recorded activity.
   */
  public function reset(): void {
    $this->pending = [];
    $this->database->truncate(self::TABLE)->execute();
  }

  /**
   * Writes pending counts.
   */
  public function destruct(): void {
    if (!$this->pending) {
      return;
    }
    $pending = $this->pending;
    $this->pending = [];
    try {
      $this->write($pending);
    }
    catch (\Throwable $e) {
      // Counts are a convenience; losing some must never break the request
      // whose mail or outbound call was already guarded.
      $this->logger->error('Environment Guard could not record its activity: @message', ['@message' => $e->getMessage()]);
    }
  }

  /**
   * Writes counts with one read and one upsert per item and category.
   *
   * @param array<string, array<string, int>> $pending
   *   Increments by category and item.
   */
  private function write(array $pending): void {
    $now = $this->time->getRequestTime();
    foreach ($pending as $category => $items) {
      $known = $this->database->select(self::TABLE, 'a')
        ->fields('a', ['item'])
        ->condition('category', $category)
        ->execute()?->fetchCol() ?? [];
      $known = array_flip(array_map('strval', $known));
      $count = count($known);
      $folded = [];
      foreach ($items as $item => $increment) {
        $item = (string) $item;
        if (!isset($known[$item]) && $item !== self::OTHER) {
          if ($count >= self::MAX_ITEMS) {
            $item = self::OTHER;
          }
          else {
            $known[$item] = TRUE;
            $count++;
          }
        }
        $folded[$item] = ($folded[$item] ?? 0) + $increment;
      }
      foreach ($folded as $item => $increment) {
        $keys = ['category' => $category, 'item' => (string) $item];
        // insertFields() replaces what keys() set, so the keys go in again.
        $this->database->merge(self::TABLE)
          ->keys($keys)
          ->insertFields($keys + ['hits' => $increment, 'last_seen' => $now])
          ->updateFields(['last_seen' => $now])
          ->expression('hits', '[hits] + :increment', [':increment' => $increment])
          ->execute();
      }
    }
  }

}
