<?php

declare(strict_types=1);

namespace Drupal\environment_guard_test\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Stands in for the Mailgun module's send queue worker.
 *
 * Same plugin ID and item shape (a stdClass with a "message" array in
 * Mailgun's API format); instead of calling Mailgun, it records what it
 * would send.
 */
#[QueueWorker(
  id: 'mailgun_send_mail',
  title: new TranslatableMarkup('Mailgun send queue stand-in'),
  cron: ['time' => 5],
)]
final class MailgunStandInQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The state key holding what would have been sent.
   */
  public const SENT = 'environment_guard_test.mailgun_sent';

  /**
   * Constructs a MailgunStandInQueueWorker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected StateInterface $state,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self($configuration, $plugin_id, $plugin_definition, $container->get('state'));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $sent = $this->state->get(self::SENT, []);
    $sent[] = $data instanceof \stdClass ? ($data->message ?? NULL) : NULL;
    $this->state->set(self::SENT, $sent);
  }

}
