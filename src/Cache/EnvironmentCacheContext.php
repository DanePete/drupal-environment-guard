<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Cache;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;

/**
 * Varies cached output by the environment in force.
 *
 * Render caches live in the database and travel with a clone. Output that
 * depends on the environment carries this context, so entries rendered on
 * production never match on a copy.
 *
 * Cache context ID: 'environment_guard_environment'.
 */
final class EnvironmentCacheContext implements CacheContextInterface {

  /**
   * Constructs an EnvironmentCacheContext.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    protected EnvironmentResolverInterface $environmentResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel(): string {
    return (string) new TranslatableMarkup('Environment Guard environment');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext(): string {
    return $this->environmentResolver->getEnvironment()->key();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return new CacheableMetadata();
  }

}
