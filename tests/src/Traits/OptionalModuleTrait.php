<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Traits;

use Composer\Semver\Semver;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Tests\UnitTestCase;

/**
 * Skips a test when an optional module it integrates with cannot be used.
 *
 * The integration tests run wherever the module is installed (drupal.org CI
 * installs the require-dev packages) and say plainly why they did not run
 * elsewhere, instead of failing on a missing module.
 */
trait OptionalModuleTrait {

  /**
   * Marks the test skipped unless every module is present and supports core.
   *
   * @param list<string> $modules
   *   Module machine names.
   */
  protected static function skipUnlessModulesUsable(array $modules): void {
    // Runs before setUp() has booted anything: the root is worked out from
    // core's own test classes, and neither the file cache nor the test-module
    // scan is used.
    $root = dirname((string) (new \ReflectionClass(UnitTestCase::class))->getFileName(), 5);
    $found = (new ExtensionDiscovery($root, FALSE))->scan('module', FALSE);
    foreach ($modules as $module) {
      if (!isset($found[$module])) {
        static::markTestSkipped(sprintf('The optional %s module is not installed.', $module));
      }
      // Extension paths are relative to the Drupal root.
      $info_file = $root . '/' . $found[$module]->getPathname();
      if (!is_readable($info_file)) {
        static::fail(sprintf('The %s module was found but %s cannot be read.', $module, $info_file));
      }
      $info = Yaml::decode((string) file_get_contents($info_file));
      $requirement = is_array($info) && is_string($info['core_version_requirement'] ?? NULL) ? $info['core_version_requirement'] : '';
      if ($requirement === '' || !Semver::satisfies(\Drupal::VERSION, $requirement)) {
        static::markTestSkipped(sprintf('The %s module does not support Drupal %s (it requires %s).', $module, \Drupal::VERSION, $requirement ?: 'nothing'));
      }
    }
  }

  /**
   * Calls a method on a service from an optional module.
   *
   * Dynamic, so the suite can be analyzed without the optional module.
   *
   * @param object $object
   *   The object.
   * @param string $method
   *   The method.
   * @param mixed ...$arguments
   *   The arguments.
   */
  protected static function callOptional(object $object, string $method, mixed ...$arguments): mixed {
    return $object->{$method}(...$arguments);
  }

}
