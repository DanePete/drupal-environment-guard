<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Kernel;

use Drupal\environment_guard\Plugin\Validation\Constraint\EnvironmentGuardHostPatternConstraintValidator;
use Drupal\environment_guard\Plugin\Validation\Constraint\EnvironmentGuardMailPolicyConstraintValidator;
use Drupal\environment_guard\Policy\PolicyResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the configuration is fully validatable and validated.
 */
#[CoversClass(EnvironmentGuardHostPatternConstraintValidator::class)]
#[CoversClass(EnvironmentGuardMailPolicyConstraintValidator::class)]
#[Group('environment_guard')]
#[RunTestsInSeparateProcesses]
final class ConfigSchemaTest extends EnvironmentGuardKernelTestBase {

  /**
   * Validates settings with one policy section changed.
   *
   * @param string $name
   *   The section: mail, http, cron, payment or webhooks.
   * @param array<string, mixed> $section
   *   Values merged into the development policy section.
   *
   * @return list<string>
   *   "property path: message" for each violation.
   */
  private function violations(string $name, array $section): array {
    $data = $this->config('environment_guard.settings')->getRawData();
    $data['policies']['development'][$name] = $section + $data['policies']['development'][$name];
    $violations = $this->container->get('config.typed')->createFromNameAndData('environment_guard.settings', $data)->validate();
    $messages = [];
    foreach ($violations as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
    }
    return $messages;
  }

  /**
   * The shipped configuration is valid and matches the code defaults.
   */
  public function testInstalledConfigIsValid(): void {
    $data = $this->config('environment_guard.settings')->getRawData();
    $this->assertSame([], iterator_to_array($this->container->get('config.typed')->createFromNameAndData('environment_guard.settings', $data)->validate()));
    $this->assertSame(['staging', 'development', 'local'], array_keys($data['policies']));
    foreach ($data['policies'] as $row) {
      $row['mail']['subject_prefix'] = '';
      $this->assertSame(PolicyResolver::DEFAULT_POLICY, $row, 'config/install and the code default agree.');
    }
  }

  /**
   * Invalid values are rejected with a useful message.
   *
   * @param string $name
   *   The section.
   * @param array<string, mixed> $section
   *   The change.
   * @param string $expected
   *   Text the violations must contain.
   */
  #[DataProvider('providerInvalid')]
  public function testInvalid(string $name, array $section, string $expected): void {
    $violations = $this->violations($name, $section);
    $this->assertNotEmpty($violations);
    $this->assertStringContainsString($expected, implode("\n", $violations));
  }

  /**
   * Data for testInvalid().
   *
   * @return array<string, array{string, array<string, mixed>, string}>
   *   Cases.
   */
  public static function providerInvalid(): array {
    return [
      'mail mode' => ['mail', ['mode' => 'sometimes'], 'policies.development.mail.mode'],
      'reroute needs an address' => [
        'mail',
        ['mode' => 'reroute', 'reroute_to' => []],
        'Rerouting mail needs at least one address',
      ],
      'reroute address' => [
        'mail',
        ['mode' => 'reroute', 'reroute_to' => ['not-an-address']],
        'not a valid email address',
      ],
      'recipient pattern' => ['mail', ['allowed_recipients' => ['everyone']], 'is not an address or an address pattern'],
      'subject line break' => ['mail', ['subject_prefix' => "[dev]\nBcc: x@example.org"], 'cannot contain line breaks'],
      'subject too long' => [
        'mail',
        ['subject_prefix' => str_repeat('x', 65)],
        'policies.development.mail.subject_prefix',
      ],
      'http mode' => ['http', ['mode' => 'open'], 'policies.development.http.mode'],
      'host pattern' => ['http', ['denied_hosts' => ['https://erp.example.com/']], 'is not a host pattern'],
      'module pattern' => ['cron', ['disabled_modules' => ['acme erp']], 'not a valid module name pattern'],
      'payment mode' => ['payment', ['mode' => 'live'], 'policies.development.payment.mode'],
      'status code' => ['webhooks', ['status_code' => 500], 'policies.development.webhooks.status_code'],
      'route pattern' => ['webhooks', ['refused_routes' => ['commerce payment']], 'not a valid route name pattern'],
    ];
  }

  /**
   * Good values pass.
   */
  public function testValid(): void {
    $this->assertSame([], $this->violations('mail', [
      'mode' => 'reroute',
      'reroute_to' => ['qa@example.test'],
      'allowed_recipients' => ['*@acme.example', 'qa+*@example.test'],
    ]));
    $this->assertSame([], $this->violations('http', [
      'mode' => 'allowlist',
      'allowed_hosts' => ['*', '.example.com', '10.0.0.0/8', 'fd00::/8', 'solr'],
    ]));
    $this->assertSame([], $this->violations('webhooks', [
      'refused_routes' => ['commerce_payment.notify', 'acme_*'],
      'status_code' => 202,
    ]));
  }

}
