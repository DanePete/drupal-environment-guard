<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard;

use Drupal\environment_guard\Environment\EnvironmentVariablesInterface;

/**
 * Describes a made-up host to the detectors.
 *
 * Tests run inside containers that set real variables (DDEV sets
 * IS_DDEV_PROJECT), so detection is always fed from here instead.
 */
final class FakeEnvironmentVariables implements EnvironmentVariablesInterface {

  /**
   * The variables, shared so kernel tests can change them after the build.
   *
   * @var array<string, string>
   */
  public static array $values = [];

  /**
   * Constructs a FakeEnvironmentVariables.
   *
   * @param array<string, string>|null $own
   *   Variables for this instance; NULL reads the shared ones.
   */
  public function __construct(
    private readonly ?array $own = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function get(string $name): ?string {
    $values = $this->own ?? self::$values;
    $value = $values[$name] ?? NULL;
    return $value === NULL || trim($value) === '' ? NULL : trim($value);
  }

}
