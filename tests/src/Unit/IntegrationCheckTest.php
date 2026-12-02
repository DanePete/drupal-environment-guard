<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\environment_guard\Cache\EnvironmentCacheContext;
use Drupal\environment_guard\Check\IntegrationCheck;
use Drupal\environment_guard\Environment\Detection;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentResolverInterface;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Policy\Policy;
use Drupal\environment_guard\Policy\PolicyResolver;
use Drupal\environment_guard\Policy\PolicyResolverInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the coverage check against modules that change what can be guarded.
 */
#[CoversClass(IntegrationCheck::class)]
#[CoversClass(EnvironmentCacheContext::class)]
#[Group('environment_guard')]
final class IntegrationCheckTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Runs the check with the given modules installed.
   *
   * @param list<string> $modules
   *   Installed modules.
   * @param \Drupal\environment_guard\Policy\Policy|null $policy
   *   The policy in force.
   * @param bool $attached
   *   Whether the cron guard attached.
   *
   * @return array<string, string>
   *   Severity values keyed by finding ID.
   */
  private function findings(array $modules, ?Policy $policy, bool $attached = TRUE): array {
    $module_handler = $this->createStub(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturnCallback(static fn (string $module): bool => in_array($module, $modules, TRUE));
    $policies = $this->createStub(PolicyResolverInterface::class);
    $policies->method('getActivePolicy')->willReturn($policy);
    $findings = [];
    foreach ((new IntegrationCheck($module_handler, $policies, $attached))->run() as $finding) {
      $findings[$finding->id] = $finding->severity->value;
    }
    return $findings;
  }

  /**
   * A development policy, optionally skipping a module's cron jobs.
   *
   * @param bool $skips_cron
   *   Whether the policy lists a module whose cron jobs are skipped.
   * @param bool $holds_after_copy
   *   Whether cron jobs outside core are held after a database copy, as the
   *   shipped policy does.
   */
  private function policy(bool $skips_cron, bool $holds_after_copy = TRUE): Policy {
    $row = PolicyResolver::DEFAULT_POLICY;
    $row['cron']['disabled_modules'] = $skips_cron ? ['acme_erp'] : [];
    $row['cron']['quarantine_after_clone'] = $holds_after_copy;
    return PolicyResolver::fromArray(new Environment('dev', EnvironmentType::Development, 'settings'), $row);
  }

  /**
   * Each coverage gap is reported, more loudly when it matters.
   */
  public function testCoverage(): void {
    $this->assertSame([], $this->findings([], $this->policy(FALSE)));
    $this->assertSame([], $this->findings(['ultimate_cron'], NULL), 'Production has nothing to report.');

    // A runner that calls hook_cron() itself matters as soon as anything
    // depends on filtering cron jobs: a listed module, or the hold after a
    // database copy, which the shipped policy turns on.
    $this->assertSame(['integration.ultimate_cron' => 'info'], $this->findings(['ultimate_cron'], $this->policy(FALSE, FALSE)));
    $this->assertSame(['integration.ultimate_cron' => 'warning'], $this->findings(['ultimate_cron'], $this->policy(FALSE)), 'The hold after a copy does not reach its jobs.');
    $this->assertSame(['integration.ultimate_cron' => 'warning'], $this->findings(['ultimate_cron'], $this->policy(TRUE)));
    $this->assertSame(['integration.cron_not_attached' => 'info'], $this->findings([], $this->policy(FALSE, FALSE), FALSE));
    $this->assertSame(['integration.cron_not_attached' => 'warning'], $this->findings([], $this->policy(FALSE), FALSE), 'The hold after a copy cannot work.');
    $this->assertSame(['integration.cron_not_attached' => 'error'], $this->findings([], $this->policy(TRUE), FALSE));
    $this->assertSame(['integration.cron_not_attached' => 'error'], $this->findings([], $this->policy(TRUE, FALSE), FALSE));

    $this->assertSame(['integration.symfony_mailer' => 'warning'], $this->findings(['symfony_mailer'], $this->policy(FALSE)));
    $this->assertSame([], $this->findings(['symfony_mailer', 'mailer_transport'], $this->policy(FALSE)), 'Symfony Mailer 2.x transports are covered.');
    $this->assertSame(['integration.reroute_email' => 'info'], $this->findings(['reroute_email'], $this->policy(FALSE)));

    // Deferred mail and runners the guard covers in their own way.
    $this->assertSame(['integration.queue_mail' => 'info'], $this->findings(['queue_mail'], $this->policy(FALSE)));
    $this->assertSame(['integration.mailgun' => 'info'], $this->findings(['mailgun'], $this->policy(FALSE)));
    $this->assertSame(['integration.advancedqueue' => 'info'], $this->findings(['advancedqueue'], $this->policy(FALSE)));

    // Clients with their own HTTP stack, which outbound filtering never sees.
    $this->assertSame([
      'integration.search_api_solr' => 'warning',
      'integration.commerce_stripe' => 'info',
      'integration.s3fs' => 'warning',
    ], $this->findings(['search_api_solr', 'commerce_stripe', 's3fs'], $this->policy(FALSE)));
  }

  /**
   * The cache context varies by environment name and type.
   */
  public function testCacheContext(): void {
    $resolver = $this->createStub(EnvironmentResolverInterface::class);
    $resolver->method('getEnvironment')->willReturn(new Environment('pr-42', EnvironmentType::Development, 'pantheon'));
    $resolver->method('getDetection')->willReturn(new Detection(new Environment('pr-42', EnvironmentType::Development, 'pantheon'), Detection::REASON_PLATFORM, []));
    $context = new EnvironmentCacheContext($resolver);
    $this->assertSame('development:pr-42', $context->getContext());
    $this->assertSame([], $context->getCacheableMetadata()->getCacheTags());
    $this->assertSame('Environment Guard environment', EnvironmentCacheContext::getLabel());
  }

}
