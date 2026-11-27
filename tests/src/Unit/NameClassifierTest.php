<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Environment\NameClassifier;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests turning environment names into types.
 */
#[CoversClass(NameClassifier::class)]
#[Group('environment_guard')]
final class NameClassifierTest extends UnitTestCase {

  /**
   * Built-in names, case and whitespace insensitive.
   */
  #[DataProvider('providerBuiltIn')]
  public function testBuiltIn(string $name, EnvironmentType $expected): void {
    $this->assertSame($expected, (new NameClassifier())->classify($name));
  }

  /**
   * Data for testBuiltIn().
   *
   * @return array<string, array{string, \Drupal\environment_guard\Environment\EnvironmentType}>
   *   Cases.
   */
  public static function providerBuiltIn(): array {
    return [
      'live' => ['live', EnvironmentType::Production],
      'PROD upper case' => ['PROD', EnvironmentType::Production],
      'production padded' => ['  production ', EnvironmentType::Production],
      'test' => ['test', EnvironmentType::Staging],
      'uat' => ['uat', EnvironmentType::Staging],
      'pre-production' => ['pre-production', EnvironmentType::Staging],
      'dev' => ['dev', EnvironmentType::Development],
      'preview' => ['preview', EnvironmentType::Development],
      'local' => ['local', EnvironmentType::Local],
      'unknown name stays unknown' => ['acme-blue', EnvironmentType::Unknown],
      'empty' => ['', EnvironmentType::Unknown],
      'production-like but not listed' => ['production2', EnvironmentType::Unknown],
    ];
  }

  /**
   * Site-specific names extend and override the built-in ones.
   */
  public function testExtraNames(): void {
    $classifier = new NameClassifier([
      'Blue' => 'production',
      'green' => 'STAGING',
      'test' => 'development',
      'broken' => 'not-a-type',
      7 => 'local',
      'array' => ['production'],
    ]);
    $this->assertSame(EnvironmentType::Production, $classifier->classify('blue'));
    $this->assertSame(EnvironmentType::Staging, $classifier->classify('Green'));
    $this->assertSame(EnvironmentType::Development, $classifier->classify('test'), 'A site mapping beats a built-in name.');
    $this->assertSame(EnvironmentType::Unknown, $classifier->classify('broken'), 'An invalid type is ignored.');
    $this->assertSame(EnvironmentType::Unknown, $classifier->classify('array'));
    $this->assertSame(EnvironmentType::Production, $classifier->classify('live'));
  }

}
