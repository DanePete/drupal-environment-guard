<?php

declare(strict_types=1);

namespace Drupal\Tests\environment_guard\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\environment_guard\Check\CheckInterface;
use Drupal\environment_guard\Check\CheckRunner;
use Drupal\environment_guard\Check\EnvironmentIndicatorCheck;
use Drupal\environment_guard\Check\Finding;
use Drupal\environment_guard\Check\Severity;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Tests running checks, ordering findings and reading indicator labels.
 */
#[CoversClass(CheckRunner::class)]
#[CoversClass(Finding::class)]
#[CoversClass(Severity::class)]
#[CoversClass(EnvironmentIndicatorCheck::class)]
#[Group('environment_guard')]
final class CheckRunnerTest extends UnitTestCase {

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
   * Builds a check returning fixed findings, or throwing.
   *
   * @param string $id
   *   The check ID.
   * @param list<\Drupal\environment_guard\Check\Finding>|null $findings
   *   The findings, or NULL to throw.
   */
  private function check(string $id, ?array $findings): CheckInterface {
    return new class($id, $findings) implements CheckInterface {

      /**
       * Constructs the check.
       *
       * @param string $checkId
       *   The ID.
       * @param list<\Drupal\environment_guard\Check\Finding>|null $findings
       *   The findings.
       */
      public function __construct(
        private string $checkId,
        private ?array $findings,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return $this->checkId;
      }

      /**
       * {@inheritdoc}
       */
      public function label(): TranslatableMarkup {
        return new TranslatableMarkup('Check @id', ['@id' => $this->checkId]);
      }

      /**
       * {@inheritdoc}
       */
      public function run(): array {
        if ($this->findings === NULL) {
          throw new \RuntimeException('Broken on purpose.');
        }
        return $this->findings;
      }

    };
  }

  /**
   * Findings are ordered worst first and stable within a severity.
   */
  public function testOrderingAndFailure(): void {
    $finding = static fn (string $id, Severity $severity): Finding => new Finding($id, $severity, new TranslatableMarkup('@id', ['@id' => $id]));
    $runner = new CheckRunner([
      $this->check('a', [$finding('a.info', Severity::Info), $finding('a.error', Severity::Error)]),
      $this->check('b', NULL),
      $this->check('c', [
        $finding('c.ok', Severity::Ok),
        $finding('c.warning', Severity::Warning),
        $finding('c.error', Severity::Error),
      ]),
      new \stdClass(),
    ], new NullLogger());

    $this->assertCount(3, $runner->getChecks());
    $findings = $runner->run();
    $this->assertSame(['a.error', 'check.failed', 'c.error', 'c.warning', 'a.info', 'c.ok'], array_map(static fn (Finding $f): string => $f->id, $findings));
    $this->assertSame('b', $findings[1]->check, 'A failing check is reported under its own ID.');
    $this->assertSame(Severity::Error, CheckRunner::worst($findings));
    $this->assertSame(Severity::Ok, CheckRunner::worst([]));
  }

  /**
   * The plain-text form strips markup and keeps placeholders' text.
   */
  public function testToArray(): void {
    $finding = new Finding('x.y', Severity::Warning, new TranslatableMarkup('Gateway %name & co', ['%name' => 'Acme <Pay>']), new TranslatableMarkup('Use <code>@code</code>.', ['@code' => "\$settings['x']"]), 'payment');
    $this->assertSame([
      'id' => 'x.y',
      'check' => 'payment',
      'severity' => 'warning',
      'title' => 'Gateway Acme <Pay> & co',
      'description' => "Use \$settings['x'].",
    ], $finding->toArray());
  }

  /**
   * Severities order and map to the status report.
   */
  public function testSeverity(): void {
    $this->assertLessThan(Severity::Error->weight(), Severity::Warning->weight());
    $this->assertSame('Danger', (string) Severity::Error->label());
    $this->assertSame(RequirementSeverity::Error, Severity::Error->requirementSeverity());
    $this->assertSame(RequirementSeverity::OK, Severity::Ok->requirementSeverity());
  }

  /**
   * Reading environment_indicator labels.
   */
  public function testIndicatorLabels(): void {
    $this->assertTrue(EnvironmentIndicatorCheck::claimsProduction('Production'));
    $this->assertTrue(EnvironmentIndicatorCheck::claimsProduction('LIVE site'));
    $this->assertTrue(EnvironmentIndicatorCheck::claimsProduction('prod'));
    $this->assertFalse(EnvironmentIndicatorCheck::claimsProduction('Staging'));
    $this->assertFalse(EnvironmentIndicatorCheck::claimsProduction('Local (DDEV)'));
    $this->assertFalse(EnvironmentIndicatorCheck::claimsProduction('Multidev pr-12'));
    $this->assertNull(EnvironmentIndicatorCheck::claimsProduction('Blue'));
    $this->assertNull(EnvironmentIndicatorCheck::claimsProduction('Productivity tools'), 'Whole words only.');
  }

  /**
   * A label that names a copy is not a production label.
   *
   * "Pre-production" and "Non-prod" contain a production word. Read as
   * production, they raise a false warning on the copy they describe, and
   * hide the one disagreement that matters: a copy that believes it is
   * production while its label says otherwise.
   */
  public function testIndicatorLabelsForCopies(): void {
    $copies = [
      'Pre-production',
      'Pre-prod',
      'preprod',
      'Pre production',
      'Non-production',
      'Non-prod',
      'nonprod',
      'Not production',
      'Pre-live',
      'UAT / pre-prod',
    ];
    foreach ($copies as $label) {
      $this->assertFalse(EnvironmentIndicatorCheck::claimsProduction($label), $label);
    }
    $this->assertTrue(EnvironmentIndicatorCheck::claimsProduction('Production (EU)'));
    $this->assertTrue(EnvironmentIndicatorCheck::claimsProduction('Live'));

    // A label that names both a copy and production says neither.
    $mixed = [
      'Staging (copy of production)',
      'Dev: production data',
      'Live (not a test)',
      'Pre-production and production',
    ];
    foreach ($mixed as $label) {
      $this->assertNull(EnvironmentIndicatorCheck::claimsProduction($label), $label);
    }
  }

}
