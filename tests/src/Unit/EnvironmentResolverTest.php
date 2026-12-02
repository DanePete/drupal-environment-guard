<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Detection;
use Drupal\environment_guard\Environment\Detector\AcquiaDetector;
use Drupal\environment_guard\Environment\Detector\CustomVariableDetector;
use Drupal\environment_guard\Environment\Detector\DdevDetector;
use Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface;
use Drupal\environment_guard\Environment\Detector\LandoDetector;
use Drupal\environment_guard\Environment\Detector\PantheonDetector;
use Drupal\environment_guard\Environment\EnvironmentResolver;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\Tests\environment_guard\FakeEnvironmentVariables;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the rules that decide the environment.
 */
#[CoversClass(EnvironmentResolver::class)]
#[CoversClass(Detection::class)]
#[Group('environment_guard')]
final class EnvironmentResolverTest extends UnitTestCase {

  /**
   * Builds a resolver over a made-up process environment.
   *
   * @param array<string, string> $variables
   *   The variables.
   * @param array<string, mixed>|null $settings
   *   $settings['environment_guard'], or NULL for none.
   */
  private function resolve(array $variables, ?array $settings = NULL): Detection {
    new Settings($settings === NULL ? [] : ['environment_guard' => $settings]);
    $fake = new FakeEnvironmentVariables($variables);
    // The same order as the service priorities.
    $resolver = new EnvironmentResolver([
      new CustomVariableDetector($fake),
      new DdevDetector($fake),
      new LandoDetector($fake),
      new PantheonDetector($fake),
      new AcquiaDetector($fake),
      new \stdClass(),
    ]);
    $this->assertCount(5, $resolver->getDetectors(), 'Services that are not detectors are ignored.');
    return $resolver->getDetection();
  }

  /**
   * Nothing at all: lockdown.
   */
  public function testNothingMeansLockdown(): void {
    $detection = $this->resolve([]);
    $this->assertTrue($detection->isLockdown());
    $this->assertSame(EnvironmentType::Unknown, $detection->environment->type);
    $this->assertSame(Detection::REASON_FALLBACK, $detection->reason);
    $this->assertSame('lockdown', $detection->fallback);
    $this->assertFalse($detection->fallbackApplied);
    $this->assertSame([], $detection->candidates);
  }

  /**
   * The fallback can only be changed in settings.php, and only to a type.
   */
  public function testFallback(): void {
    $detection = $this->resolve([], ['fallback' => 'development']);
    $this->assertFalse($detection->isLockdown());
    $this->assertSame(EnvironmentType::Development, $detection->environment->type);
    $this->assertTrue($detection->fallbackApplied);

    $detection = $this->resolve([], ['fallback' => 'Production']);
    $this->assertTrue($detection->environment->isProduction(), 'A site may opt out of the fail-safe.');

    foreach (['unknown', 'nonsense', ''] as $invalid) {
      $detection = $this->resolve([], ['fallback' => $invalid]);
      $this->assertTrue($detection->isLockdown(), "Fallback '$invalid' is ignored.");
      $this->assertSame('lockdown', $detection->fallback);
    }
    $this->assertTrue($this->resolve([], ['fallback' => ['development']])->isLockdown());
  }

  /**
   * Settings.php declarations, with and without a type.
   */
  public function testSettings(): void {
    $detection = $this->resolve([], ['environment' => 'live']);
    $this->assertSame('live', $detection->environment->name);
    $this->assertTrue($detection->environment->isProduction());
    $this->assertSame(Detection::REASON_SETTINGS, $detection->reason);
    $this->assertSame('settings', $detection->environment->source);

    $detection = $this->resolve([], ['environment' => 'blue', 'type' => 'staging']);
    $this->assertSame(EnvironmentType::Staging, $detection->environment->type);
    $this->assertSame('blue', $detection->environment->name);

    $detection = $this->resolve([], ['type' => 'development']);
    $this->assertSame('development', $detection->environment->name, 'The type names the environment when no name is given.');

    $detection = $this->resolve([], ['environment' => 'blue']);
    $this->assertTrue($detection->isLockdown(), 'An unrecognizable name gets the fail-safe.');
    $this->assertSame('blue', $detection->environment->name);

    $detection = $this->resolve([], ['environment' => 'blue', 'types' => ['blue' => 'production']]);
    $this->assertTrue($detection->environment->isProduction());

    $detection = $this->resolve([], ['environment' => 'dev', 'type' => 'bogus']);
    $this->assertSame(EnvironmentType::Development, $detection->environment->type, 'An invalid type falls back to the name.');
  }

  /**
   * A production declaration loses to a platform that says otherwise.
   */
  public function testProductionClaimOverruled(): void {
    $detection = $this->resolve(['IS_DDEV_PROJECT' => 'true'], ['environment' => 'live']);
    $this->assertSame(EnvironmentType::Local, $detection->environment->type);
    $this->assertSame('ddev', $detection->environment->source);
    $this->assertSame(Detection::REASON_OVERRULED, $detection->reason);
    $this->assertNotNull($detection->overruled);
    $this->assertSame('live', $detection->overruled->name);
    $this->assertCount(1, $detection->disagreements());

    // A production claim by one platform loses to another's non-production
    // answer too: a DDEV copy configured with Pantheon's live variable.
    $detection = $this->resolve(['IS_DDEV_PROJECT' => 'true', 'PANTHEON_ENVIRONMENT' => 'live']);
    $this->assertSame(EnvironmentType::Local, $detection->environment->type);

    $detection = $this->resolve(['APP_ENV' => 'production', 'PANTHEON_ENVIRONMENT' => 'test'], ['variable' => 'APP_ENV']);
    $this->assertSame(EnvironmentType::Staging, $detection->environment->type);
    $this->assertSame(Detection::REASON_OVERRULED, $detection->reason);
  }

  /**
   * Force makes the settings.php declaration win over a local tool.
   */
  public function testForce(): void {
    $detection = $this->resolve(['IS_DDEV_PROJECT' => 'true'], ['environment' => 'live', 'force' => TRUE]);
    $this->assertTrue($detection->environment->isProduction());
    $this->assertSame(Detection::REASON_SETTINGS, $detection->reason);
    $this->assertNull($detection->overruled);
    $this->assertTrue($detection->forced);
    $this->assertCount(1, $detection->disagreements(), 'The disagreement is still reported.');

    $detection = $this->resolve(['IS_DDEV_PROJECT' => 'true'], ['environment' => 'mystery', 'force' => TRUE]);
    $this->assertTrue($detection->isLockdown(), 'A forced unknown name is the fail-safe, not the platform.');
  }

  /**
   * Force never wins over a hosting platform that says non-production.
   *
   * On hosts that share one settings.php across environments, a forced
   * production line would otherwise disarm every copy.
   */
  public function testForceDoesNotOverruleHostingPlatforms(): void {
    $platforms = [
      'Pantheon dev' => ['PANTHEON_ENVIRONMENT' => 'dev'],
      'Pantheon test' => ['PANTHEON_ENVIRONMENT' => 'test'],
      'Acquia non-production' => ['AH_SITE_ENVIRONMENT' => 'prod', 'AH_NON_PRODUCTION' => '1'],
      'Acquia stage' => ['AH_SITE_ENVIRONMENT' => 'stg'],
      'a variable' => ['ACME_ENV' => 'staging'],
    ];
    foreach ($platforms as $label => $variables) {
      $detection = $this->resolve($variables, [
        'environment' => 'live',
        'type' => 'production',
        'force' => TRUE,
        'variable' => 'ACME_ENV',
      ]);
      $this->assertFalse($detection->environment->isProduction(), $label);
      $this->assertSame(Detection::REASON_OVERRULED, $detection->reason, $label);
      $this->assertTrue($detection->forced, $label);
      $this->assertNotNull($detection->overruled, $label);
    }
  }

  /**
   * A forced name the fallback turns into production loses to a platform too.
   *
   * With the fallback set to "production", an unrecognized name is a
   * production claim like "live" is. Force must not carry it past a hosting
   * platform that says staging or development.
   */
  public function testForcedFallbackDoesNotOverruleHostingPlatforms(): void {
    $settings = [
      'environment' => 'blue',
      'force' => TRUE,
      'fallback' => 'production',
      'variable' => 'ACME_ENV',
    ];
    $platforms = [
      'Pantheon test' => ['PANTHEON_ENVIRONMENT' => 'test'],
      'Pantheon Multidev' => ['PANTHEON_ENVIRONMENT' => 'pr-42'],
      'Acquia non-production' => ['AH_SITE_ENVIRONMENT' => 'prod', 'AH_NON_PRODUCTION' => '1'],
      'a variable' => ['ACME_ENV' => 'staging'],
    ];
    foreach ($platforms as $label => $variables) {
      $detection = $this->resolve($variables, $settings);
      $this->assertFalse($detection->environment->isProduction(), $label);
      $this->assertContains($detection->environment->type, EnvironmentType::guarded(), $label);
      $this->assertSame(Detection::REASON_OVERRULED, $detection->reason, $label);
      $this->assertFalse($detection->fallbackApplied, $label);
      $this->assertNotNull($detection->overruled, $label);
      $this->assertSame('blue', $detection->overruled->name, $label);
      $this->assertTrue($detection->overruled->isProduction(), $label . ': the report names the claim that lost.');
    }

    // Force still wins over a local tool, and the fallback still applies
    // when nothing else answers.
    $detection = $this->resolve(['IS_DDEV_PROJECT' => 'true'], $settings);
    $this->assertTrue($detection->environment->isProduction());
    $this->assertTrue($detection->fallbackApplied);
    $this->assertNull($detection->overruled);
    $detection = $this->resolve([], $settings);
    $this->assertTrue($detection->environment->isProduction());
    $this->assertTrue($detection->fallbackApplied);

    // Without the fallback the same name stays the fail-safe.
    $detection = $this->resolve(['PANTHEON_ENVIRONMENT' => 'test'], ['environment' => 'blue', 'force' => TRUE]);
    $this->assertTrue($detection->isLockdown());
  }

  /**
   * A detector that throws is ignored, logged, and not taken as production.
   */
  public function testFailingDetector(): void {
    new Settings(['environment_guard' => ['environment' => 'live']]);
    $fake = new FakeEnvironmentVariables(['PANTHEON_ENVIRONMENT' => 'dev']);
    $failing = $this->createStub(EnvironmentDetectorInterface::class);
    $failing->method('id')->willReturn('acme_broken');
    $failing->method('label')->willReturn('Acme broken');
    $failing->method('detect')->willThrowException(new \RuntimeException('Acme API unreachable'));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->with($this->stringContains('failed and was ignored'), $this->callback(
      static fn (array $context): bool => $context['@detector'] === 'acme_broken' && $context['@message'] === 'Acme API unreachable',
    ));
    $resolver = new EnvironmentResolver([$failing, new PantheonDetector($fake)], static fn (): LoggerInterface => $logger);
    $detection = $resolver->getDetection();
    $this->assertSame(['acme_broken' => 'Acme API unreachable'], $detection->failures);
    $this->assertSame(EnvironmentType::Development, $detection->environment->type, 'The other detectors still decide.');

    // Alone, a failing detector leaves the environment unknown: lockdown.
    new Settings([]);
    $detection = (new EnvironmentResolver([$failing]))->getDetection();
    $this->assertTrue($detection->isLockdown());
    $this->assertSame(['acme_broken' => 'Acme API unreachable'], $detection->failures);
  }

  /**
   * A non-production declaration needs no help and is not overruled.
   */
  public function testNonProductionClaimWins(): void {
    $detection = $this->resolve(['PANTHEON_ENVIRONMENT' => 'live'], ['environment' => 'dev']);
    $this->assertSame(EnvironmentType::Development, $detection->environment->type, 'The less trusting answer wins.');
    $this->assertSame(Detection::REASON_SETTINGS, $detection->reason);
    $this->assertCount(1, $detection->disagreements());
  }

  /**
   * An unrecognizable settings.php name does not outrank a platform.
   */
  public function testUnknownSettingsNameYieldsToPlatform(): void {
    $detection = $this->resolve(['PANTHEON_ENVIRONMENT' => 'test'], ['environment' => 'blue']);
    $this->assertSame(EnvironmentType::Staging, $detection->environment->type);
    $this->assertSame(Detection::REASON_PLATFORM, $detection->reason);
    $this->assertCount(2, $detection->candidates);
  }

  /**
   * Higher-priority detectors are asked first.
   */
  public function testPriority(): void {
    $detection = $this->resolve(['LANDO' => 'ON', 'PANTHEON_ENVIRONMENT' => 'lando']);
    $this->assertSame('lando', $detection->environment->source);
    $this->assertSame(['lando', 'pantheon'], array_map(static fn ($c) => $c->source, $detection->candidates));

    $detection = $this->resolve(['AH_SITE_ENVIRONMENT' => 'prod', 'AH_PRODUCTION' => '1']);
    $this->assertTrue($detection->environment->isProduction());
    $this->assertSame([], $detection->disagreements());
  }

  /**
   * The answer is memoized until reset.
   */
  public function testMemoizedUntilReset(): void {
    new Settings(['environment_guard' => ['environment' => 'dev']]);
    $resolver = new EnvironmentResolver([]);
    $this->assertSame(EnvironmentType::Development, $resolver->getEnvironment()->type);
    new Settings(['environment_guard' => ['environment' => 'live']]);
    $this->assertSame(EnvironmentType::Development, $resolver->getEnvironment()->type);
    $resolver->reset();
    $this->assertTrue($resolver->getEnvironment()->isProduction());
  }

  /**
   * A malformed settings value is treated as absent.
   */
  public function testMalformedSettings(): void {
    new Settings(['environment_guard' => 'live']);
    $resolver = new EnvironmentResolver([]);
    $this->assertTrue($resolver->getDetection()->isLockdown());
  }

}
