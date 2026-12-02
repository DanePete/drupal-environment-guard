<?php

declare(strict_types=1);

namespace Drupal\environment_guard_test\Plugin\Mail;

use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\Plugin\Mail\PhpMail;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Core's PHP mailer with the final mail() call recorded instead of made.
 *
 * Everything core does to a message before it calls PHP's mail() still
 * happens, including how it splits the Cc and Bcc headers into addresses. A
 * test therefore sees the recipient lines a mail server would be handed, and
 * nothing is ever sent.
 */
#[Mail(
  id: 'environment_guard_test_php_mail',
  label: new TranslatableMarkup('Recording PHP mailer'),
  description: new TranslatableMarkup("Core's PHP mailer, recording what it would hand to mail()."),
)]
final class RecordingPhpMail extends PhpMail implements ContainerFactoryPluginInterface {

  /**
   * The state key the calls are recorded under.
   */
  public const STATE_KEY = 'environment_guard_test.php_mail';

  /**
   * The state service.
   */
  protected StateInterface $state;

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
    $plugin = new self();
    $plugin->state = $container->get('state');
    return $plugin;
  }

  /**
   * {@inheritdoc}
   *
   * @param string $to
   *   The To value.
   * @param string $subject
   *   The subject.
   * @param string $message
   *   The body.
   * @param array<string, string>|string $additional_headers
   *   The header lines.
   * @param string $additional_params
   *   Command line options.
   */
  protected function doMail(string $to, string $subject, string $message, array|string $additional_headers = [], string $additional_params = ''): bool {
    $calls = $this->state->get(self::STATE_KEY, []);
    $calls = is_array($calls) ? $calls : [];
    $calls[] = [
      'to' => $to,
      'headers' => is_array($additional_headers) ? implode("\n", $additional_headers) : $additional_headers,
    ];
    $this->state->set(self::STATE_KEY, $calls);
    return TRUE;
  }

}
