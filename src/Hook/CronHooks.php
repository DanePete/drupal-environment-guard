<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\environment_guard\Marker\CloneMarker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cron hook implementations.
 */
final class CronHooks {

  /**
   * Constructs a CronHooks object.
   *
   * @param \Drupal\environment_guard\Marker\CloneMarker $marker
   *   The clone marker.
   * @param \Psr\Log\LoggerInterface $logger
   *   The environment_guard logger channel.
   */
  public function __construct(
    protected CloneMarker $marker,
    #[Autowire(service: 'logger.channel.environment_guard')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Records the environment so the next check can tell where the database
   * has been. One key-value read per cron run; a write only on change.
   */
  #[Hook('cron')]
  public function cron(): void {
    $previous = $this->marker->getMarker();
    if ($this->marker->update() && $previous !== NULL) {
      $this->logger->warning('This database was last used on the @from environment and is now on another one. Run drush environment-guard:check.', ['@from' => $previous['name']]);
    }
  }

}
