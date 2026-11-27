<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Functional;

use Drupal\environment_guard\Marker\CloneMarker;
use Drupal\Tests\BrowserTestBase;

/**
 * Base for Environment Guard browser tests.
 *
 * The site under test runs in whatever container runs the tests (DDEV sets
 * IS_DDEV_PROJECT, drupal.org CI sets nothing), so every test declares its
 * environment with "force", which settings.php allows for exactly this.
 */
abstract class EnvironmentGuardBrowserTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['environment_guard', 'environment_guard_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSiteEnvironment(['environment' => 'dev', 'type' => 'development']);
    // The installer recorded whatever environment the test runner was in
    // (DDEV's container, or nothing on CI), so every test starts as a site
    // whose database has not moved.
    $this->container->get('keyvalue')->get(CloneMarker::COLLECTION)->deleteAll();
  }

  /**
   * Writes $settings['environment_guard'] into the site's settings.php.
   *
   * @param array<string, mixed> $guard
   *   The settings; "force" is added.
   */
  protected function setSiteEnvironment(array $guard): void {
    $this->writeSettings([
      'settings' => [
        'environment_guard' => (object) [
          'value' => $guard + ['force' => TRUE],
          'required' => TRUE,
        ],
      ],
    ]);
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
    foreach ($changes as $section => $values) {
      $row[$section] = $values + $row[$section];
    }
    $config->set('policies.' . $type, $row)->save();
  }

}
