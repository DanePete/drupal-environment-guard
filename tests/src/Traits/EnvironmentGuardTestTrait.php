<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Traits;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Payment\PaymentGatewayOverrides;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\environment_guard\Policy\PolicyResolver;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;

/**
 * Puts a kernel test on a chosen environment and policy.
 */
trait EnvironmentGuardTestTrait {

  /**
   * Declares the environment through settings, as settings.php would.
   *
   * @param array<string, mixed> $guard
   *   The $settings['environment_guard'] array.
   * @param array<string, string> $variables
   *   The process environment the detectors see.
   */
  protected function setGuardSettings(array $guard, array $variables = []): void {
    FakeEnvironmentVariables::$values = $variables;
    $settings = Settings::getAll();
    $settings['environment_guard'] = $guard;
    new Settings($settings);
    $this->resetGuard();
  }

  /**
   * Puts the site on an environment type.
   *
   * @param string $type
   *   One of production, staging, development or local.
   * @param string|null $name
   *   The environment name; defaults to the type.
   */
  protected function setEnvironment(string $type, ?string $name = NULL): void {
    $this->setGuardSettings(['environment' => $name ?? $type, 'type' => $type]);
  }

  /**
   * Leaves the environment undetermined, so lockdown applies.
   */
  protected function setUnknownEnvironment(): void {
    $this->setGuardSettings([]);
  }

  /**
   * Replaces part of one environment type's policy.
   *
   * @param string $type
   *   One of staging, development or local.
   * @param array<string, array<string, mixed>> $changes
   *   Sections to merge into the stored policy.
   */
  protected function setPolicy(string $type, array $changes): void {
    $config = $this->config('environment_guard.settings');
    $row = $config->get('policies.' . $type);
    $row = is_array($row) ? $row : PolicyResolver::DEFAULT_POLICY;
    foreach ($changes as $section => $values) {
      $row[$section] = $values + ($row[$section] ?? []);
    }
    $config->set('policies.' . $type, $row)->save();
    $this->resetGuard();
  }

  /**
   * Forgets memoized environment, policy and overridden configuration.
   */
  protected function resetGuard(): void {
    $this->container->get('environment_guard.environment_resolver')->reset();
    $this->container->get('environment_guard.policy_resolver')->reset();
    // Registered only with Commerce Payment.
    $overrides = $this->container->get('environment_guard.payment_gateway_overrides', ContainerInterface::NULL_ON_INVALID_REFERENCE);
    if ($overrides instanceof PaymentGatewayOverrides) {
      $overrides->reset();
    }
    $this->container->get('config.factory')->reset();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

  /**
   * Flushes buffered activity and returns it.
   *
   * @return array<string, list<array{item: string, count: int, last: int}>>
   *   The activity.
   */
  protected function activity(): array {
    return $this->container->get('environment_guard.activity')->getActivity();
  }

}
