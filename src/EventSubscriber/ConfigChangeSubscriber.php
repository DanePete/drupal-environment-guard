<?php

declare(strict_types=1);

namespace Drupal\environment_guard\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\environment_guard\Config\ConfigCredentialScan;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps memoized policies and the credential scan in step with configuration.
 */
final class ConfigChangeSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a ConfigChangeSubscriber.
   *
   * @param \Drupal\environment_guard\Policy\PolicyResolverInterface $policies
   *   The policy resolver.
   * @param \Drupal\environment_guard\Config\ConfigCredentialScan $credentialScan
   *   The credential scan.
   */
  public function __construct(
    protected PolicyResolverInterface $policies,
    protected ConfigCredentialScan $credentialScan,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::SAVE => 'onChange',
      ConfigEvents::DELETE => 'onChange',
      ConfigEvents::RENAME => 'onChange',
    ];
  }

  /**
   * Reacts to a saved, deleted or renamed configuration object.
   */
  public function onChange(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'environment_guard.settings') {
      $this->policies->reset();
    }
    $this->credentialScan->changed();
  }

}
