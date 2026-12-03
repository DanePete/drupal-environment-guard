<?php

declare(strict_types=1);

namespace Drupal\environment_guard_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Hook implementations for Environment Guard tests.
 */
final class TestHooks {

  /**
   * Constructs a TestHooks object.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_mail().
   *
   * @param string $key
   *   The mail key.
   * @param array<string, mixed> $message
   *   The message.
   * @param array<string, mixed> $params
   *   Parameters: optional 'cc' and 'bcc' header values, and 'headers',
   *   more headers by name.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $message['subject'] = 'Your order at Acme';
    $message['body'][] = 'Thank you for your order.';
    foreach (['cc' => 'Cc', 'bcc' => 'Bcc'] as $param => $header) {
      if (!empty($params[$param])) {
        $message['headers'][$header] = $params[$param];
      }
    }
    foreach (is_array($params['headers'] ?? NULL) ? $params['headers'] : [] as $name => $value) {
      $message['headers'][$name] = $value;
    }
  }

  /**
   * Implements hook_mail_alter().
   *
   * Adds a Bcc late, as some modules do, to prove the guard runs after it.
   *
   * @param array<string, mixed> $message
   *   The message.
   */
  #[Hook('mail_alter')]
  public function mailAlter(array &$message): void {
    if (!empty($message['params']['late_bcc'])) {
      $message['headers']['Bcc'] = $message['params']['late_bcc'];
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->state->set('environment_guard_test.cron_ran', TRUE);
  }

}
