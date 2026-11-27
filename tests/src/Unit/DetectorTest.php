<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Detector\AcquiaDetector;
use Drupal\environment_guard\Environment\Detector\CustomVariableDetector;
use Drupal\environment_guard\Environment\Detector\DdevDetector;
use Drupal\environment_guard\Environment\Detector\EnvironmentGuardVariableDetector;
use Drupal\environment_guard\Environment\Detector\LagoonDetector;
use Drupal\environment_guard\Environment\Detector\LandoDetector;
use Drupal\environment_guard\Environment\Detector\PantheonDetector;
use Drupal\environment_guard\Environment\Detector\PlatformShDetector;
use Drupal\environment_guard\Environment\Detector\TugboatDetector;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

// cspell:ignore bvxea
/**
 * Tests each platform detector against its documented variables.
 */
#[CoversClass(AcquiaDetector::class)]
#[CoversClass(CustomVariableDetector::class)]
#[CoversClass(DdevDetector::class)]
#[CoversClass(EnvironmentGuardVariableDetector::class)]
#[CoversClass(LagoonDetector::class)]
#[CoversClass(LandoDetector::class)]
#[CoversClass(PantheonDetector::class)]
#[CoversClass(PlatformShDetector::class)]
#[CoversClass(TugboatDetector::class)]
#[Group('environment_guard')]
final class DetectorTest extends UnitTestCase {

  /**
   * Each detector maps its variables to the right name and type.
   *
   * @param class-string<\Drupal\environment_guard\Environment\Detector\DetectorBase> $class
   *   The detector class.
   * @param array<string, string> $variables
   *   The process environment.
   * @param string|null $name
   *   The expected name, or NULL when the detector should not answer.
   * @param \Drupal\environment_guard\Environment\EnvironmentType|null $type
   *   The expected type.
   */
  #[DataProvider('providerDetectors')]
  public function testDetect(string $class, array $variables, ?string $name, ?EnvironmentType $type): void {
    $detector = new $class(new FakeEnvironmentVariables($variables));
    $result = $detector->detect();
    if ($name === NULL) {
      $this->assertNull($result);
      return;
    }
    $this->assertNotNull($result);
    $this->assertSame($name, $result->name);
    $this->assertSame($type, $result->type);
    $this->assertSame($detector->id(), $result->source);
    $this->assertNotSame('', $result->variable);
  }

  /**
   * Data for testDetect().
   *
   * @return array<string, array{class-string, array<string, string>, string|null, \Drupal\environment_guard\Environment\EnvironmentType|null}>
   *   Cases.
   */
  public static function providerDetectors(): array {
    $p = EnvironmentType::Production;
    $s = EnvironmentType::Staging;
    $d = EnvironmentType::Development;
    $l = EnvironmentType::Local;
    $own = EnvironmentGuardVariableDetector::class;
    return [
      'own variable, recognized name' => [$own, ['ENVIRONMENT_GUARD_ENVIRONMENT' => 'live'], 'live', $p],
      'own variable, name and type' => [
        $own,
        ['ENVIRONMENT_GUARD_ENVIRONMENT' => 'blue', 'ENVIRONMENT_GUARD_TYPE' => 'Staging'],
        'blue',
        $s,
      ],
      'own variable, type only' => [$own, ['ENVIRONMENT_GUARD_TYPE' => 'local'], 'local', $l],
      'own variable, unrecognized name' => [
        $own,
        ['ENVIRONMENT_GUARD_ENVIRONMENT' => 'blue'],
        'blue',
        EnvironmentType::Unknown,
      ],
      'own variable, invalid type' => [
        $own,
        ['ENVIRONMENT_GUARD_ENVIRONMENT' => 'dev', 'ENVIRONMENT_GUARD_TYPE' => 'bogus'],
        'dev',
        $d,
      ],
      'own variable absent' => [$own, ['APP_ENV' => 'production'], NULL, NULL],
      'ddev' => [DdevDetector::class, ['IS_DDEV_PROJECT' => 'true'], 'ddev', $l],
      'ddev upper case' => [DdevDetector::class, ['IS_DDEV_PROJECT' => 'TRUE'], 'ddev', $l],
      'ddev absent' => [DdevDetector::class, [], NULL, NULL],
      'ddev false' => [DdevDetector::class, ['IS_DDEV_PROJECT' => 'false'], NULL, NULL],
      'lando' => [LandoDetector::class, ['LANDO' => 'ON'], 'lando', $l],
      'lando off' => [LandoDetector::class, ['LANDO' => 'OFF'], NULL, NULL],
      'tugboat with name' => [
        TugboatDetector::class,
        ['TUGBOAT_PREVIEW_ID' => '5f1a', 'TUGBOAT_PREVIEW_NAME' => 'pr-12'],
        'pr-12',
        $d,
      ],
      'tugboat id only' => [TugboatDetector::class, ['TUGBOAT_PREVIEW_ID' => '5f1a'], 'tugboat-5f1a', $d],
      'pantheon live' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'live'], 'live', $p],
      'pantheon test' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'test'], 'test', $s],
      'pantheon dev' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'dev'], 'dev', $d],
      'pantheon multidev' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'pr-42'], 'pr-42', $d],
      'pantheon multidev named like live' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'live2'], 'live2', $d],
      'pantheon in lando' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => 'lando'], 'lando', $l],
      'pantheon absent' => [PantheonDetector::class, ['PANTHEON_ENVIRONMENT' => '  '], NULL, NULL],
      'acquia prod' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'prod'], 'prod', $p],
      'acquia prod with marker' => [
        AcquiaDetector::class,
        ['AH_SITE_ENVIRONMENT' => 'prod', 'AH_PRODUCTION' => '1'],
        'prod',
        $p,
      ],
      'acquia marker on odd name' => [
        AcquiaDetector::class,
        ['AH_SITE_ENVIRONMENT' => 'blue', 'AH_PRODUCTION' => '1'],
        'blue',
        $p,
      ],
      'acquia marker without name' => [AcquiaDetector::class, ['AH_PRODUCTION' => '1'], 'prod', $p],
      'acquia site factory live' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01live'], '01live', $p],
      'acquia test' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'test'], 'test', $s],
      'acquia site factory test' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01test'], '01test', $s],
      'acquia stg' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'stg'], 'stg', $s],
      'acquia dev' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'dev'], 'dev', $d],
      'acquia site factory dev' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01dev'], '01dev', $d],
      'acquia site factory devup' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01devup'], '01devup', $d],
      'acquia site factory testup' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01testup'], '01testup', $d],
      'acquia site factory update' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => '01update'], '01update', $d],
      'acquia cloud delivery environment' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'ode17'], 'ode17', $d],
      'acquia ide' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'ide'], 'ide', $d],
      'acquia ra' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'ra'], 'ra', $d],
      'acquia unknown name' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'blue'], 'blue', $d],
      'acquia non-production marker beats prod name' => [
        AcquiaDetector::class,
        ['AH_SITE_ENVIRONMENT' => 'prod', 'AH_NON_PRODUCTION' => '1'],
        'prod',
        $d,
      ],
      'acquia non-production marker keeps staging' => [
        AcquiaDetector::class,
        ['AH_SITE_ENVIRONMENT' => 'test', 'AH_NON_PRODUCTION' => '1'],
        'test',
        $s,
      ],
      'acquia lando' => [AcquiaDetector::class, ['AH_SITE_ENVIRONMENT' => 'LANDO'], 'LANDO', $l],
      'acquia absent' => [AcquiaDetector::class, [], NULL, NULL],
      'platform.sh production' => [
        PlatformShDetector::class,
        ['PLATFORM_ENVIRONMENT_TYPE' => 'production', 'PLATFORM_ENVIRONMENT' => 'main-bvxea6i'],
        'main-bvxea6i',
        $p,
      ],
      'platform.sh staging' => [
        PlatformShDetector::class,
        ['PLATFORM_ENVIRONMENT_TYPE' => 'staging', 'PLATFORM_BRANCH' => 'staging'],
        'staging',
        $s,
      ],
      'platform.sh development' => [
        PlatformShDetector::class,
        ['PLATFORM_ENVIRONMENT_TYPE' => 'development'],
        'development',
        $d,
      ],
      'platform.sh undocumented type' => [
        PlatformShDetector::class,
        ['PLATFORM_ENVIRONMENT_TYPE' => 'other'],
        'other',
        $d,
      ],
      'lagoon production' => [
        LagoonDetector::class,
        ['LAGOON_ENVIRONMENT_TYPE' => 'production', 'LAGOON_ENVIRONMENT' => 'main'],
        'main',
        $p,
      ],
      'lagoon development' => [
        LagoonDetector::class,
        ['LAGOON_ENVIRONMENT_TYPE' => 'development', 'LAGOON_GIT_BRANCH' => 'feature-x'],
        'feature-x',
        $d,
      ],
      'lagoon local stack' => [
        LagoonDetector::class,
        ['LAGOON_ENVIRONMENT_TYPE' => 'local', 'LAGOON_ENVIRONMENT' => 'local'],
        'local',
        EnvironmentType::Local,
      ],
    ];
  }

  /**
   * The custom variable comes from settings.php and is classified by name.
   */
  public function testCustomVariable(): void {
    $variables = new FakeEnvironmentVariables(['APP_ENV' => 'prod', 'SITE_ROLE' => 'blue']);
    $detect = static function (array $settings) use ($variables): ?Environment {
      new Settings($settings);
      return (new CustomVariableDetector($variables))->detect();
    };

    $this->assertNull($detect([]), 'Without settings the detector stays silent.');

    $result = $detect(['environment_guard' => ['variable' => 'APP_ENV']]);
    $this->assertNotNull($result);
    $this->assertSame(EnvironmentType::Production, $result->type);
    $this->assertSame('APP_ENV', $result->variable);

    $result = $detect(['environment_guard' => ['variable' => 'SITE_ROLE']]);
    $this->assertSame(EnvironmentType::Unknown, $result?->type, 'An unrecognized value is unknown, not guessed.');

    $result = $detect(['environment_guard' => ['variable' => 'SITE_ROLE', 'types' => ['blue' => 'staging']]]);
    $this->assertSame(EnvironmentType::Staging, $result?->type);

    $this->assertNull($detect(['environment_guard' => ['variable' => 'NOT_SET']]));
    $this->assertNull($detect(['environment_guard' => ['variable' => 'BAD NAME; rm']]), 'A malformed variable name is ignored.');
  }

}
