<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Marker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Remembers, in the database, which environment last used the database.
 *
 * This is the one thing the module deliberately stores: the database cannot
 * say which environment it is on, but it can say where it has been. When the
 * runtime environment differs from the recorded one, the database came from
 * somewhere else, usually a clone from production, and its caches, search
 * index state and queued work came with it.
 *
 * Written on install, by cron and by the post-clone check; only ever when the
 * environment changes, so production writes one row once. An unidentified
 * environment is never recorded: "unknown" is the absence of an answer, not
 * an identity, and recording it would make a production whose command line
 * cannot see the environment variables flip the marker on every Drush cron.
 */
final class CloneMarker {

  /**
   * The key-value collection.
   */
  public const COLLECTION = 'environment_guard';

  /**
   * Constructs a CloneMarker.
   *
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $keyValueFactory
   *   The key-value factory.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected KeyValueFactoryInterface $keyValueFactory,
    protected EnvironmentResolverInterface $environmentResolver,
    protected TimeInterface $time,
  ) {}

  /**
   * Memoized answer of isUnacknowledged(), keyed by environment key.
   *
   * @var array<string, bool>
   */
  private array $unacknowledged = [];

  /**
   * The recorded environment, if any.
   *
   * @return array{name: string, type: string, recorded: int}|null
   *   The marker.
   */
  public function getMarker(): ?array {
    $marker = $this->store()->get('marker');
    if (!is_array($marker) || !is_string($marker['name'] ?? NULL) || !is_string($marker['type'] ?? NULL)) {
      return NULL;
    }
    return ['name' => $marker['name'], 'type' => $marker['type'], 'recorded' => (int) ($marker['recorded'] ?? 0)];
  }

  /**
   * The last detected move to another environment, if any.
   *
   * @return array{from_name: string, from_type: string, to_name: string, to_type: string, detected: int}|null
   *   The move.
   */
  public function getLastMove(): ?array {
    $move = $this->store()->get('last_move');
    if (!is_array($move) || !is_string($move['from_name'] ?? NULL)) {
      return NULL;
    }
    return [
      'from_name' => $move['from_name'],
      'from_type' => (string) ($move['from_type'] ?? ''),
      'to_name' => (string) ($move['to_name'] ?? ''),
      'to_type' => (string) ($move['to_type'] ?? ''),
      'detected' => (int) ($move['detected'] ?? 0),
    ];
  }

  /**
   * Whether the database was last used by another environment.
   */
  public function isFromElsewhere(): bool {
    $marker = $this->getMarker();
    $environment = $this->environmentResolver->getEnvironment();
    return $marker !== NULL && ($marker['name'] !== $environment->name || $marker['type'] !== $environment->type->value);
  }

  /**
   * Whether the database arrived from elsewhere and nobody acknowledged it.
   *
   * TRUE from the first request on a copy (the marker names another
   * environment) until acknowledge(), including after cron has recorded the
   * move. Cron and queue workers ask this for every module and queue, so the
   * answer is kept for the rest of the request.
   */
  public function isUnacknowledged(): bool {
    $key = $this->environmentResolver->getEnvironment()->key();
    return $this->unacknowledged[$key] ??= ($this->isFromElsewhere() || $this->getLastMove() !== NULL);
  }

  /**
   * The type of environment an unacknowledged copy came from.
   *
   * @return string|null
   *   An environment type value, or NULL when nothing is unacknowledged.
   */
  public function getUnacknowledgedSourceType(): ?string {
    if ($this->isFromElsewhere()) {
      return $this->getMarker()['type'] ?? NULL;
    }
    return $this->getLastMove()['from_type'] ?? NULL;
  }

  /**
   * Records the current environment, noting a move when it changed.
   *
   * @return bool
   *   TRUE when a move was detected and recorded.
   */
  public function update(): bool {
    $environment = $this->environmentResolver->getEnvironment();
    if ($environment->type === EnvironmentType::Unknown) {
      return FALSE;
    }
    $marker = $this->getMarker();
    if ($marker !== NULL && $marker['name'] === $environment->name && $marker['type'] === $environment->type->value) {
      return FALSE;
    }
    $now = $this->time->getRequestTime();
    $moved = $marker !== NULL;
    if ($moved) {
      $this->store()->set('last_move', [
        'from_name' => $marker['name'],
        'from_type' => $marker['type'],
        'to_name' => $environment->name,
        'to_type' => $environment->type->value,
        'detected' => $now,
      ]);
    }
    $this->store()->set('marker', [
      'name' => $environment->name,
      'type' => $environment->type->value,
      'recorded' => $now,
    ]);
    $this->unacknowledged = [];
    return $moved;
  }

  /**
   * Forgets the last move, once someone has dealt with it.
   */
  public function acknowledge(): void {
    $this->store()->delete('last_move');
    $this->unacknowledged = [];
  }

  /**
   * The key-value store.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

}
