<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

use Drupal\environment_guard\Environment\Environment;

/**
 * Everything enforced on one non-production environment.
 */
final class Policy {

  /**
   * Constructs a Policy.
   *
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment it applies to.
   * @param \Drupal\environment_guard\Policy\MailPolicy $mail
   *   Mail.
   * @param \Drupal\environment_guard\Policy\HttpPolicy $http
   *   Outbound HTTP.
   * @param \Drupal\environment_guard\Policy\CronPolicy $cron
   *   Cron and queues.
   * @param \Drupal\environment_guard\Policy\PaymentPolicy $payment
   *   Payment gateways.
   * @param \Drupal\environment_guard\Policy\WebhookPolicy $webhooks
   *   Webhooks.
   * @param bool $lockdown
   *   Whether this is the built-in lockdown policy for an unknown
   *   environment.
   */
  public function __construct(
    public readonly Environment $environment,
    public readonly MailPolicy $mail,
    public readonly HttpPolicy $http,
    public readonly CronPolicy $cron,
    public readonly PaymentPolicy $payment,
    public readonly WebhookPolicy $webhooks,
    public readonly bool $lockdown = FALSE,
  ) {}

}
