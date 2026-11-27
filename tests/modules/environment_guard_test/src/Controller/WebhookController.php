<?php

declare(strict_types=1);

namespace Drupal\environment_guard_test\Controller;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pretends to process a webhook.
 */
final class WebhookController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Constructs a WebhookController.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Records that the webhook was processed.
   */
  public function receive(): Response {
    $this->state->set('environment_guard_test.webhook_processed', TRUE);
    return new Response('webhook processed', 200, ['Content-Type' => 'text/plain']);
  }

  /**
   * A plain page.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(): array {
    return ['#markup' => 'An ordinary page.'];
  }

}
