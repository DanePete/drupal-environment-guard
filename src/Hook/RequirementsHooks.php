<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\Severity;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;

/**
 * Status report entries.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * Constructs a RequirementsHooks object.
   *
   * @param \Drupal\environment_guard\Check\CheckRunner $checkRunner
   *   The check runner.
   * @param \Drupal\environment_guard\Environment\EnvironmentResolverInterface $environmentResolver
   *   The environment resolver.
   */
  public function __construct(
    protected CheckRunner $checkRunner,
    protected EnvironmentResolverInterface $environmentResolver,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $detection = $this->environmentResolver->getDetection();
    $environment = $detection->environment;
    $findings = $this->checkRunner->run();
    $worst = CheckRunner::worst($findings);

    $items = [];
    foreach ($findings as $finding) {
      if ($finding->severity->weight() >= Severity::Warning->weight()) {
        $items[] = $this->t('@severity: @title', [
          '@severity' => $finding->severity->label(),
          '@title' => $finding->title,
        ]);
      }
    }
    $description = [];
    if ($items) {
      $description['findings'] = ['#theme' => 'item_list', '#items' => $items];
    }
    $description['link'] = Link::fromTextAndUrl(
      $this->t('View the Environment Guard report'),
      Url::fromRoute('environment_guard.report'),
    )->toRenderable();

    return [
      'environment_guard' => [
        'title' => $this->t('Environment Guard'),
        'value' => $detection->isLockdown()
          ? $this->t('Unknown environment: lockdown policy in force')
          : $this->t('@type environment %name', ['@type' => $environment->type->label(), '%name' => $environment->name]),
        'description' => $description,
        'severity' => ($worst->weight() >= Severity::Warning->weight() ? $worst : Severity::Ok)->requirementSeverity(),
      ],
    ];
  }

}
