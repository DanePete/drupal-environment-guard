<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;

/**
 * Runs every registered check.
 */
final class CheckRunner {

  /**
   * The checks.
   *
   * @var list<\Drupal\environment_guard\Check\CheckInterface>
   */
  private array $checks = [];

  /**
   * Constructs a CheckRunner.
   *
   * @param iterable<object> $checks
   *   Services tagged environment_guard.check; anything not implementing
   *   CheckInterface is ignored.
   * @param \Psr\Log\LoggerInterface $logger
   *   The environment_guard logger channel.
   */
  public function __construct(
    iterable $checks,
    protected LoggerInterface $logger,
  ) {
    foreach ($checks as $check) {
      if ($check instanceof CheckInterface) {
        $this->checks[] = $check;
      }
    }
  }

  /**
   * Runs the checks.
   *
   * A check that throws becomes an error finding instead of hiding the
   * others: a check that cannot run is itself something to look at.
   *
   * @return list<\Drupal\environment_guard\Check\Finding>
   *   Findings, worst first, in check order within a severity.
   */
  public function run(): array {
    $findings = [];
    foreach ($this->checks as $check) {
      try {
        foreach ($check->run() as $finding) {
          $findings[] = $finding->withCheck($check->id());
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('The @check check failed: @message', [
          '@check' => $check->id(),
          '@message' => $e->getMessage(),
        ]);
        $findings[] = new Finding(
          'check.failed',
          Severity::Error,
          new TranslatableMarkup('The @check check could not run', ['@check' => $check->label()]),
          new TranslatableMarkup('The error was logged to the environment_guard channel.'),
          $check->id(),
        );
      }
    }
    $order = array_keys($findings);
    usort($order, static function (int $a, int $b) use ($findings): int {
      return [$findings[$b]->severity->weight(), $a] <=> [$findings[$a]->severity->weight(), $b];
    });
    return array_map(static fn (int $key): Finding => $findings[$key], $order);
  }

  /**
   * The worst severity in a set of findings.
   *
   * @param list<\Drupal\environment_guard\Check\Finding> $findings
   *   The findings.
   */
  public static function worst(array $findings): Severity {
    $worst = Severity::Ok;
    foreach ($findings as $finding) {
      if ($finding->severity->weight() > $worst->weight()) {
        $worst = $finding->severity;
      }
    }
    return $worst;
  }

  /**
   * The registered checks.
   *
   * @return list<\Drupal\environment_guard\Check\CheckInterface>
   *   The checks.
   */
  public function getChecks(): array {
    return $this->checks;
  }

}
