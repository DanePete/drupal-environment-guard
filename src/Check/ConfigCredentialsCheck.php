<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Config\ConfigCredentialScan;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;

/**
 * Reports credentials stored in configuration.
 *
 * Outside production a live-format key is a danger wherever it is stored:
 * any module reading it can act on the production account. Other credential
 * formats are a warning everywhere, because configuration is exported to
 * the code repository; such values belong in the Key module.
 */
final class ConfigCredentialsCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Most findings reported per kind, so the report stays readable.
   */
  public const LIMIT = 20;

  /**
   * Whether the next run skips the cached scan.
   */
  private bool $fresh = FALSE;

  /**
   * Constructs a ConfigCredentialsCheck.
   *
   * @param \Drupal\environment_guard\Config\ConfigCredentialScan $scan
   *   The credential scan.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    protected ConfigCredentialScan $scan,
    protected EnvironmentResolverInterface $environmentResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'credentials';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Credentials in configuration');
  }

  /**
   * Makes runs skip the cached scan, as the Drush command does.
   */
  public function setFresh(bool $fresh): void {
    $this->fresh = $fresh;
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $result = $this->scan->scan($this->fresh);
    $production = $this->environmentResolver->getEnvironment()->isProduction();
    $findings = [];

    $live = $result['live'];
    $secret = $result['secret'];
    if ($production) {
      // On production live keys are expected; storing them in exported
      // configuration is still worth a warning.
      $secret = array_merge($live, $secret);
      $live = [];
    }

    foreach (array_slice($live, 0, self::LIMIT) as $match) {
      $gateway = str_starts_with($match['name'], PaymentGatewayOverrides::PREFIX);
      // A danger wherever it is: a gateway the guard disables still holds
      // the key on this copy, readable and exportable.
      $findings[] = new Finding('credentials.live', Severity::Error,
        $this->t('%label (%prefix…) in %name at %path', [
          '%label' => $match['label'],
          '%prefix' => $match['prefix'],
          '%name' => $match['name'],
          '%path' => $match['path'],
        ]),
        $gateway
          ? $this->t('A live payment key is stored on this copy. Environment Guard keeps the gateway from using it, but the key should be replaced with a test key here, or kept out of the database with settings.php or the Key module.')
          : $this->t('A live credential outside production lets this copy act on the production account. Replace it with a test credential, or keep it out of the database with the Key module.'),
      );
    }
    foreach (array_slice($secret, 0, self::LIMIT) as $match) {
      $findings[] = new Finding('credentials.in_config', Severity::Warning,
        $this->t('%label (%prefix…) stored in configuration %name at %path', [
          '%label' => $match['label'],
          '%prefix' => $match['prefix'],
          '%name' => $match['name'],
          '%path' => $match['path'],
        ]),
        $this->t('Configuration is exported to the code repository and copied with the database. Store the value with the Key module instead.'),
      );
    }
    $hidden = max(0, count($live) - self::LIMIT) + max(0, count($secret) - self::LIMIT);
    if ($hidden > 0) {
      $findings[] = new Finding('credentials.more', Severity::Warning,
        $this->formatPlural($hidden, '1 more credential is not listed', '@count more credentials are not listed'),
      );
    }
    if (!$findings) {
      $findings[] = new Finding('credentials.none', Severity::Ok,
        $this->formatPlural($result['scanned'], 'No known credential formats in 1 configuration object', 'No known credential formats in @count configuration objects'),
      );
    }
    return $findings;
  }

}
