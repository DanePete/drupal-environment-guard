<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Cron\CronGate;
use Drupal\environment_guard\Environment\Detection;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Reports how the environment was identified and anything doubtful about it.
 */
final class EnvironmentCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * The settings.php array, as written there.
   */
  public const SETTING = "\$settings['environment_guard']";

  /**
   * Keys $settings['environment_guard'] understands.
   */
  public const SETTINGS_KEYS = [
    'environment',
    'type',
    'force',
    'variable',
    'types',
    'fallback',
    'lockdown_allowed_hosts',
  ];

  /**
   * Constructs an EnvironmentCheck.
   *
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   * @param \Drupal\environment_guard\Cron\CronGate $cronGate
   *   The cron gate, which says whether the lockdown reaches cron jobs.
   * @param string $sapi
   *   The PHP interface the check runs under; "cli" for Drush.
   */
  public function __construct(
    protected EnvironmentResolverInterface $environmentResolver,
    protected CronGate $cronGate,
    protected string $sapi = PHP_SAPI,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'environment';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Environment');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $detection = $this->environmentResolver->getDetection();
    $environment = $detection->environment;
    $findings = [];

    $args = [
      '%name' => $environment->name,
      '%type' => $environment->type->label(),
      '%source' => $this->sourceLabel($environment->source),
      '%variable' => $environment->variable,
    ];
    if ($detection->isLockdown()) {
      // Say only what the lockdown stops here. Where cron jobs do not pass
      // through the gate (a replaced cron service, Ultimate Cron), it stops
      // the queues and not the cron jobs.
      $filtered = $this->cronGate->filtersCronJobs();
      $code = ['@code' => "\$settings['environment_guard']['environment'] = 'live';"];
      $findings[] = new Finding('environment.lockdown', Severity::Error,
        $this->t('The environment could not be determined, so the lockdown policy is in force'),
        $filtered
          ? $this->t("All mail is blocked, outbound requests through Drupal's HTTP client are refused, cron jobs and queues outside core are suspended, payment gateways are disabled with blank credentials and webhooks are refused. Declare the environment in settings.php, for example <code>@code</code> on production.", $code)
          : $this->t("All mail is blocked, outbound requests through Drupal's HTTP client are refused, queues outside core are suspended, payment gateways are disabled with blank credentials and webhooks are refused. Cron jobs still run, because the cron runner on this site cannot be filtered. Declare the environment in settings.php, for example <code>@code</code> on production.", $code),
      );
      if ($this->sapi === 'cli') {
        $findings[] = new Finding('environment.cli_unidentified', Severity::Error,
          $this->t('The command line cannot tell which environment this is'),
          $filtered
            ? $this->t('Drush, and cron run from a crontab, see only the environment of the shell that starts them. Variables set in the PHP-FPM pool, nginx (fastcgi_param) or Apache (SetEnv) reach web requests only, so on production the command line runs in lockdown: its cron jobs, queues and mail are held. Declare the environment in settings.php, which every process reads, or set the variable for the command line too (the shell profile, the crontab, or the container environment).')
            : $this->t('Drush, and cron run from a crontab, see only the environment of the shell that starts them. Variables set in the PHP-FPM pool, nginx (fastcgi_param) or Apache (SetEnv) reach web requests only, so on production the command line runs in lockdown: its queues and mail are held. Declare the environment in settings.php, which every process reads, or set the variable for the command line too (the shell profile, the crontab, or the container environment).'),
        );
      }
    }
    elseif ($detection->fallbackApplied) {
      $findings[] = new Finding('environment.fallback', Severity::Warning,
        $this->t('Nothing identified this environment; the settings.php fallback treats it as %type', $args),
        $this->t('The fallback is set by <code>@setting</code>. Declaring the environment explicitly is safer.', ['@setting' => "\$settings['environment_guard']['fallback']"]),
      );
    }
    elseif ($environment->variable !== '') {
      $findings[] = new Finding('environment.detected', Severity::Ok,
        $this->t('%type environment %name, identified by %source (%variable)', $args),
      );
    }
    else {
      $findings[] = new Finding('environment.detected', Severity::Ok,
        $this->t('%type environment %name, identified by %source', $args),
      );
    }

    if ($detection->reason === Detection::REASON_OVERRULED && $detection->overruled) {
      $args = [
        '%source' => $this->sourceLabel($detection->overruled->source),
        '%platform' => $this->sourceLabel($environment->source),
        '%type' => $environment->type->label(),
        '@code' => "\$settings['environment_guard']['force'] = TRUE;",
      ];
      $findings[] = new Finding('environment.production_overruled', Severity::Error,
        $this->t('%source says this is production, but %platform says %type; it is treated as %type', $args),
        $detection->forced
          ? $this->t("<code>@code</code> only lets settings.php win over a local tool such as DDEV or Lando, never over a hosting platform. A forced production line in a settings.php shared by every environment is the usual cause: declare production only where it is true, for example inside a check of the platform's own variable.", $args)
          : $this->t("A production declaration copied into a non-production settings file is the usual cause. If this really is production inside a local tool's container, set <code>@code</code> beside the declaration; it does not overrule a hosting platform.", $args),
      );
    }
    foreach ($detection->failures as $detector => $message) {
      $findings[] = new Finding('environment.detector_failed', Severity::Warning,
        $this->t('The %detector detector failed and was ignored', ['%detector' => $this->sourceLabel($detector)]),
        $this->t('Its error: @message', ['@message' => $message]),
      );
    }
    foreach ($detection->disagreements() as $candidate) {
      if ($candidate === $detection->overruled) {
        continue;
      }
      $findings[] = new Finding('environment.disagreement', Severity::Warning,
        $this->t('%source reports %name (%type), which disagrees with the environment in force', [
          '%source' => $this->sourceLabel($candidate->source),
          '%name' => $candidate->name,
          '%type' => $candidate->type->label(),
        ]),
        $this->t('Only one source is used. Check that each environment declares itself consistently.'),
      );
    }

    foreach ($detection->candidates as $candidate) {
      if ($candidate->type === EnvironmentType::Unknown) {
        $findings[] = new Finding('environment.unrecognized_name', Severity::Warning,
          $this->t('%source names the environment %name, which is not a recognized name', [
            '%source' => $this->sourceLabel($candidate->source),
            '%name' => $candidate->name,
          ]),
          $this->t('Set its type with @type, or map the name with @types.', [
            '@type' => self::SETTING . "['type']",
            '@types' => self::SETTING . "['types']",
          ]),
        );
      }
    }

    $settings = Settings::get('environment_guard', []);
    if (!is_array($settings)) {
      $findings[] = new Finding('environment.settings_invalid', Severity::Warning,
        $this->t('@setting is not an array and is ignored', ['@setting' => self::SETTING]),
      );
      return $findings;
    }
    $unknown = array_diff(array_map('strval', array_keys($settings)), self::SETTINGS_KEYS);
    if ($unknown) {
      $findings[] = new Finding('environment.settings_unknown_keys', Severity::Warning,
        $this->t('@setting has keys Environment Guard does not use: %keys', [
          '@setting' => self::SETTING,
          '%keys' => implode(', ', $unknown),
        ]),
        $this->t('Check for typing errors. Known keys: %known.', ['%known' => implode(', ', self::SETTINGS_KEYS)]),
      );
    }
    if (isset($settings['type']) && (!is_string($settings['type']) || EnvironmentType::tryFrom(strtolower($settings['type'])) === NULL)) {
      $findings[] = new Finding('environment.settings_invalid_type', Severity::Warning,
        $this->t("@setting['type'] is not one of production, staging, development, local and is ignored", ['@setting' => self::SETTING]),
      );
    }
    if (isset($settings['fallback']) && $detection->fallback !== strtolower(trim((string) (is_scalar($settings['fallback']) ? $settings['fallback'] : '')))) {
      $findings[] = new Finding('environment.settings_invalid_fallback', Severity::Warning,
        $this->t("@setting['fallback'] is not lockdown, staging, development, local or production; lockdown applies", ['@setting' => self::SETTING]),
      );
    }
    if (isset($settings['fallback']) && $detection->fallback === EnvironmentType::Production->value) {
      // Applied, it means this very environment is unguarded because nobody
      // declared it.
      $applied = $detection->fallbackApplied && $environment->isProduction();
      $findings[] = new Finding('environment.fallback_production', $applied ? Severity::Error : Severity::Warning,
        $applied
          ? $this->t('Nothing identified this environment, and the fallback treats it as production, so nothing is guarded')
          : $this->t('The fallback treats unidentified environments as production'),
        $this->t('An environment nobody declared, such as a fresh copy on a new host, will not be guarded.'),
      );
    }
    return $findings;
  }

  /**
   * A readable name for a detection source.
   */
  private function sourceLabel(string $source): string {
    if ($source === 'settings') {
      return 'settings.php';
    }
    if ($source === 'fallback') {
      return (string) $this->t('the fallback');
    }
    foreach ($this->environmentResolver->getDetectors() as $detector) {
      if ($detector->id() === $source) {
        return $detector->label();
      }
    }
    return $source;
  }

}
