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
   *
   * Declares the environment before the site is installed. Setting up loads
   * the front page through the test browser, whose HTTP client runs in this
   * process with this site's outbound guard; without a declared environment
   * the guard judges the test runner's own surroundings, and on drupal.org CI
   * that is an unknown environment, which refuses the request.
   */
  protected function prepareSettings(): void {
    parent::prepareSettings();
    $this->writeSettings([
      'settings' => [
        'environment_guard' => (object) [
          'value' => ['environment' => 'dev', 'type' => 'development', 'force' => TRUE],
          'required' => TRUE,
        ],
      ],
    ]);
  }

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
    $value = $guard + ['force' => TRUE];
    $this->writeSettings([
      'settings' => [
        'environment_guard' => (object) [
          'value' => $value,
          'required' => TRUE,
        ],
      ],
    ]);
    // Only the site reads this: the test runner, whose HTTP client is the
    // test browser's, keeps the development environment prepareSettings()
    // gave it, so a test can lock the site down and still browse it.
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
