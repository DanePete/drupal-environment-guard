<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;

/**
 * Compares environment_indicator's label with the detected environment.
 *
 * Environment Guard does not show an indicator of its own; environment
 * indicator does that well. Its label is usually set per environment in
 * settings.php, so a label that says "Production" on a copy (or the reverse)
 * means one of the two declarations is wrong, and people trust the label.
 */
final class EnvironmentIndicatorCheck implements CheckInterface {

  use StringTranslationTrait;

  /**
   * Constructs an EnvironmentIndicatorCheck.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EnvironmentResolverInterface $environmentResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'environment_indicator';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return $this->t('Environment indicator');
  }

  /**
   * {@inheritdoc}
   */
  public function run(): array {
    $label = $this->configFactory->get('environment_indicator.indicator')->get('name');
    if (!is_string($label) || trim($label) === '') {
      return [];
    }
    $claims = self::claimsProduction($label);
    if ($claims === NULL) {
      return [];
    }
    $environment = $this->environmentResolver->getEnvironment();
    if ($claims === $environment->isProduction()) {
      return [
        new Finding('environment_indicator.agrees', Severity::Ok,
          $this->t('The environment indicator label %label agrees with the detected environment', ['%label' => $label]),
        ),
      ];
    }
    return [
      new Finding('environment_indicator.disagrees', Severity::Warning,
        $this->t('The environment indicator says %label, but this is a %type environment', [
          '%label' => $label,
          '%type' => $environment->type->label(),
        ]),
        $this->t('People act on the label. Make the indicator configuration and the Environment Guard declaration agree.'),
      ),
    ];
  }

  /**
   * Whether a label claims production, denies it, or says neither (NULL).
   *
   * "Pre-production", "Non-prod" and "Not live" contain a production word
   * and name a copy. Read as production, they would raise a false warning on
   * the copy they describe, and would agree with a copy that wrongly
   * believes it is production. A label that names both ("Staging (copy of
   * production)") says neither: guessing either way gives a wrong finding.
   */
  public static function claimsProduction(string $label): ?bool {
    $label = strtolower($label);
    $rest = preg_replace('/\b(?:(?:pre|non)[\s_-]?|not\s+)(?:prod|production|live)\b/', ' ', $label, -1, $negated) ?? $label;
    $production = preg_match('/\b(?:prod|production|live)\b/', $rest) === 1;
    $copy = $negated > 0 || preg_match('/\b(?:dev|develop|development|test|testing|stage|staging|stg|qa|uat|local|preview|sandbox|multidev)\b/', $rest) === 1;
    if ($production === $copy) {
      return NULL;
    }
    return $production;
  }

}
