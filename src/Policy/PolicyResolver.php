<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Builds policies from configuration, and the lockdown policy from code.
 *
 * The policy table lives in configuration, so it is deployed like any other
 * setting and is identical on every environment; which row applies is
 * decided at runtime. The lockdown policy for an unknown environment is
 * built here and not read from configuration, so a database edit cannot
 * loosen the fail-safe. Only settings.php can add hosts to it, through
 * $settings['environment_guard']['lockdown_allowed_hosts'].
 */
final class PolicyResolver implements PolicyResolverInterface {

  /**
   * The route that receives Commerce payment notifications.
   */
  public const COMMERCE_NOTIFY_ROUTE = 'commerce_payment.notify';

  /**
   * The policy used when configuration has no row for a type.
   *
   * Mirrors config/install (without its subject prefixes), so a missing or
   * damaged configuration object still protects.
   */
  public const DEFAULT_POLICY = [
    'mail' => [
      'mode' => 'block',
      'reroute_to' => [],
      'allowed_recipients' => [],
      'subject_prefix' => '',
    ],
    'http' => [
      'mode' => 'denylist',
      'allowed_hosts' => [],
      'denied_hosts' => [],
    ],
    'cron' => [
      'disabled_modules' => [],
      'disabled_queues' => [],
      'quarantine_after_clone' => TRUE,
    ],
    'payment' => [
      'mode' => 'test',
      'disable_live_credentials' => TRUE,
    ],
    'webhooks' => [
      'refused_routes' => [self::COMMERCE_NOTIFY_ROUTE],
      'status_code' => 403,
    ],
  ];

  /**
   * Memoized policies keyed by environment key.
   *
   * @var array<string, \Drupal\environment_guard\Policy\Policy|null>
   */
  private array $policies = [];

  /**
   * Constructs a PolicyResolver.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected EnvironmentResolverInterface $environmentResolver,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getActivePolicy(): ?Policy {
    return $this->getPolicyFor($this->environmentResolver->getEnvironment());
  }

  /**
   * {@inheritdoc}
   */
  public function getPolicyFor(Environment $environment): ?Policy {
    $key = $environment->key();
    if (!array_key_exists($key, $this->policies)) {
      $this->policies[$key] = $this->build($environment);
    }
    return $this->policies[$key];
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->policies = [];
  }

  /**
   * Builds the policy for an environment.
   */
  private function build(Environment $environment): ?Policy {
    if ($environment->isProduction()) {
      return NULL;
    }
    if ($environment->type === EnvironmentType::Unknown) {
      return $this->lockdown($environment);
    }
    $row = $this->configFactory->get('environment_guard.settings')->get('policies.' . $environment->type->value);
    return self::fromArray($environment, is_array($row) ? $row : self::DEFAULT_POLICY);
  }

  /**
   * Builds the lockdown policy.
   */
  private function lockdown(Environment $environment): Policy {
    $settings = Settings::get('environment_guard', []);
    $hosts = is_array($settings) && is_array($settings['lockdown_allowed_hosts'] ?? NULL) ? array_values(array_filter($settings['lockdown_allowed_hosts'], 'is_string')) : [];

    // Refuse every webhook route that any environment refuses, plus Commerce
    // payment notifications.
    $routes = [self::COMMERCE_NOTIFY_ROUTE];
    $config = $this->configFactory->get('environment_guard.settings');
    foreach (EnvironmentType::guarded() as $type) {
      $refused = $config->get('policies.' . $type->value . '.webhooks.refused_routes');
      if (is_array($refused)) {
        $routes = array_merge($routes, array_filter($refused, 'is_string'));
      }
    }

    return new Policy(
      $environment,
      new MailPolicy(MailMode::Block),
      new HttpPolicy(HttpMode::Allowlist, $hosts),
      new CronPolicy(['*'], ['*'], TRUE, TRUE),
      new PaymentPolicy(PaymentMode::Disable, TRUE),
      new WebhookPolicy(array_values(array_unique($routes)), 403),
      TRUE,
    );
  }

  /**
   * Builds a policy from a configuration row.
   *
   * Values that fail validation fall back to the protective default rather
   * than to "allow": configuration edited outside the form must not open a
   * hole.
   *
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment.
   * @param array<mixed> $row
   *   One entry of the "policies" mapping.
   */
  public static function fromArray(Environment $environment, array $row): Policy {
    $mail = is_array($row['mail'] ?? NULL) ? $row['mail'] : [];
    $http = is_array($row['http'] ?? NULL) ? $row['http'] : [];
    $cron = is_array($row['cron'] ?? NULL) ? $row['cron'] : [];
    $payment = is_array($row['payment'] ?? NULL) ? $row['payment'] : [];
    $webhooks = is_array($row['webhooks'] ?? NULL) ? $row['webhooks'] : [];

    return new Policy(
      $environment,
      new MailPolicy(
        MailMode::tryFrom((string) ($mail['mode'] ?? '')) ?? MailMode::Block,
        self::strings($mail['reroute_to'] ?? []),
        self::strings($mail['allowed_recipients'] ?? []),
        str_replace(["\r", "\n"], '', is_string($mail['subject_prefix'] ?? NULL) ? $mail['subject_prefix'] : ''),
      ),
      new HttpPolicy(
        HttpMode::tryFrom((string) ($http['mode'] ?? '')) ?? HttpMode::Denylist,
        self::strings($http['allowed_hosts'] ?? []),
        self::strings($http['denied_hosts'] ?? []),
      ),
      new CronPolicy(
        self::strings($cron['disabled_modules'] ?? []),
        self::strings($cron['disabled_queues'] ?? []),
        FALSE,
        // Only an explicit FALSE turns it off.
        ($cron['quarantine_after_clone'] ?? TRUE) !== FALSE,
      ),
      new PaymentPolicy(
        PaymentMode::tryFrom((string) ($payment['mode'] ?? '')) ?? PaymentMode::Test,
        (bool) ($payment['disable_live_credentials'] ?? TRUE),
      ),
      new WebhookPolicy(
        self::strings($webhooks['refused_routes'] ?? []),
        is_numeric($webhooks['status_code'] ?? NULL) ? (int) $webhooks['status_code'] : 403,
      ),
    );
  }

  /**
   * Filters a value to a list of non-empty strings.
   *
   * @return list<string>
   *   The strings.
   */
  private static function strings(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $strings = [];
    foreach ($value as $item) {
      if (is_string($item) && ($item = trim($item)) !== '') {
        $strings[] = $item;
      }
    }
    return array_values(array_unique($strings));
  }

}
