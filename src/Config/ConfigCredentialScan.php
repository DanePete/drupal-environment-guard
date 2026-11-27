<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Config;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\DestructableInterface;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;

/**
 * Scans all active configuration for credentials, with a cached result.
 *
 * Scanning reads every configuration object, so the result is cached and
 * invalidated whenever configuration is saved, deleted or renamed (see
 * ConfigChangeSubscriber). A configuration import saves hundreds of objects,
 * so the first change in a request invalidates at once and later ones only
 * once more at the end of the request; within the request itself the next
 * scan is always fresh. The cache ID includes the environment, so a result
 * cached on production and cloned with the database is not reused.
 */
final class ConfigCredentialScan implements DestructableInterface {

  /**
   * The cache tag cleared on any configuration change.
   */
  public const CACHE_TAG = 'environment_guard_credential_scan';

  /**
   * Objects read per storage call.
   */
  private const CHUNK = 100;

  /**
   * Whether configuration changed in this process since the last scan.
   */
  private bool $changedSinceScan = FALSE;

  /**
   * Whether this process has already invalidated the cache.
   */
  private bool $invalidated = FALSE;

  /**
   * Whether a change came after this process's invalidation.
   */
  private bool $invalidateOnDestruct = FALSE;

  /**
   * Constructs a ConfigCredentialScan.
   *
   * @param \Drupal\Core\Config\StorageInterface $storage
   *   The active configuration storage.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The default cache bin.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    protected StorageInterface $storage,
    protected CacheBackendInterface $cache,
    protected EnvironmentResolverInterface $environmentResolver,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Notes that configuration changed.
   */
  public function changed(): void {
    $this->changedSinceScan = TRUE;
    if (!$this->invalidated) {
      $this->invalidated = TRUE;
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    else {
      $this->invalidateOnDestruct = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    if ($this->invalidateOnDestruct) {
      $this->invalidateOnDestruct = FALSE;
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
  }

  /**
   * Scans configuration.
   *
   * @param bool $fresh
   *   Skip the cache.
   *
   * @return array{live: list<array{name: string, path: string, label: string, prefix: string}>, secret: list<array{name: string, path: string, label: string, prefix: string}>, scanned: int}
   *   Matches by kind, and how many objects were read.
   */
  public function scan(bool $fresh = FALSE): array {
    $cid = 'environment_guard:credential_scan:' . $this->environmentResolver->getEnvironment()->key();
    if (!$fresh && !$this->changedSinceScan && ($cached = $this->cache->get($cid)) && is_array($cached->data)) {
      /** @var array{live: list<array{name: string, path: string, label: string, prefix: string}>, secret: list<array{name: string, path: string, label: string, prefix: string}>, scanned: int} $data */
      $data = $cached->data;
      return $data;
    }
    $result = ['live' => [], 'secret' => [], 'scanned' => 0];
    foreach (array_chunk($this->storage->listAll(), self::CHUNK) as $names) {
      foreach ($this->storage->readMultiple($names) as $name => $data) {
        $result['scanned']++;
        if (!is_array($data)) {
          continue;
        }
        foreach (CredentialScanner::findLive($data) as $match) {
          $result['live'][] = ['name' => (string) $name] + $match;
        }
        foreach (CredentialScanner::findSecrets($data) as $match) {
          $result['secret'][] = ['name' => (string) $name] + $match;
        }
      }
    }
    $this->changedSinceScan = FALSE;
    $this->cache->set($cid, $result, CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG]);
    return $result;
  }

}
