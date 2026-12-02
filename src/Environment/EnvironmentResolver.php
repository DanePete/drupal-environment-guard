<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface;

/**
 * Decides the environment from settings.php and the process environment.
 *
 * The database is never consulted. After a database clone the copy carries
 * production's configuration, state and caches, so anything stored there
 * would identify the copy as production, which is the failure this module
 * exists to prevent.
 *
 * Rules, in order:
 * 1. Candidates are $settings['environment_guard']['environment'] / ['type']
 *    first, then detectors by priority. The first candidate whose type is
 *    recognized is chosen; one that names an environment without a
 *    recognizable type does not outrank a platform that knows.
 * 2. When the chosen answer is "production" and another candidate
 *    positively recognizes a non-production environment, the non-production
 *    answer wins: a production declaration copied into a non-production
 *    settings.php must not disarm the guard.
 * 3. $settings['environment_guard']['force'] = TRUE makes the settings.php
 *    candidate win over local tools (any candidate of type "local", such as
 *    DDEV or Lando), for a production that really does run inside a local
 *    tool's container, or for tests. It never wins over a hosting platform
 *    or variable that says staging or development: on hosts that share one
 *    settings.php across environments, a forced production line would
 *    otherwise disarm every copy. The same holds for a forced name that is
 *    production only because the fallback says so.
 * 4. When nothing answers, or no answer has a recognizable type, the
 *    fallback applies: "lockdown" by default, changeable only in settings.php
 *    through $settings['environment_guard']['fallback'].
 *
 * A detector that throws is logged and treated as absent. It is not evidence
 * of production, so the answer stays on the protective side, and a bug in a
 * third-party detector cannot take the site down.
 */
final class EnvironmentResolver implements EnvironmentResolverInterface {

  /**
   * The memoized decision.
   */
  private ?Detection $detection = NULL;

  /**
   * The detectors, by descending priority.
   *
   * @var list<\Drupal\environment_guard\Environment\Detector\EnvironmentDetectorInterface>
   */
  private array $detectors;

  /**
   * Constructs an EnvironmentResolver.
   *
   * @param iterable<object> $detectors
   *   Services tagged environment_guard.detector, highest priority first;
   *   anything not implementing EnvironmentDetectorInterface is ignored.
   * @param (\Closure(): \Psr\Log\LoggerInterface)|null $logger
   *   Returns the environment_guard logger channel, for detectors that fail.
   */
  public function __construct(
    iterable $detectors,
    protected ?\Closure $logger = NULL,
  ) {
    $list = [];
    foreach ($detectors as $detector) {
      if ($detector instanceof EnvironmentDetectorInterface) {
        $list[] = $detector;
      }
    }
    $this->detectors = $list;
  }

  /**
   * {@inheritdoc}
   */
  public function getEnvironment(): Environment {
    return $this->getDetection()->environment;
  }

  /**
   * {@inheritdoc}
   */
  public function getDetection(): Detection {
    return $this->detection ??= $this->detect();
  }

  /**
   * {@inheritdoc}
   */
  public function getDetectors(): array {
    return $this->detectors;
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->detection = NULL;
  }

  /**
   * Runs the rules described on the class.
   */
  private function detect(): Detection {
    $settings = Settings::get('environment_guard', []);
    $settings = is_array($settings) ? $settings : [];
    $fallback = $this->fallback($settings);

    $candidates = [];
    if ($explicit = $this->fromSettings($settings)) {
      $candidates[] = $explicit;
    }
    $failures = [];
    foreach ($this->detectors as $detector) {
      try {
        $found = $detector->detect();
      }
      catch (\Throwable $e) {
        $failures[$detector->id()] = $e->getMessage();
        $logger = $this->logger ? ($this->logger)() : NULL;
        $logger?->error('The @detector environment detector failed and was ignored: @message', [
          '@detector' => $detector->id(),
          '@message' => $e->getMessage(),
        ]);
        continue;
      }
      if ($found) {
        $candidates[] = $found;
      }
    }

    if (!$candidates) {
      $unknown = new Environment('unknown', EnvironmentType::Unknown, 'fallback');
      return $this->applyFallback($unknown, Detection::REASON_FALLBACK, [], NULL, $fallback, $failures);
    }

    $reason = $explicit ? Detection::REASON_SETTINGS : Detection::REASON_PLATFORM;
    $forced = $explicit !== NULL && !empty($settings['force']);
    if ($forced) {
      $chosen = $explicit;
    }
    else {
      $known = array_values(array_filter($candidates, static fn (Environment $candidate): bool => $candidate->type !== EnvironmentType::Unknown));
      $chosen = $known[0] ?? $candidates[0];
      if ($chosen !== $explicit) {
        $reason = Detection::REASON_PLATFORM;
      }
    }

    // An unrecognized name that the fallback would turn into production is a
    // production claim like any other. Only a forced name can get this far
    // beside a platform that knows better, and force must not carry it past
    // that platform.
    $claim = $chosen->type === EnvironmentType::Unknown && $fallback !== 'lockdown'
      ? $chosen->withType(EnvironmentType::from($fallback))
      : $chosen;
    $overruled = NULL;
    if ($claim->isProduction()) {
      foreach ($candidates as $candidate) {
        // Force only wins over local tools.
        if ($forced && $candidate->type === EnvironmentType::Local) {
          continue;
        }
        if (in_array($candidate->type, EnvironmentType::guarded(), TRUE)) {
          $overruled = $claim;
          $chosen = $candidate;
          $reason = Detection::REASON_OVERRULED;
          break;
        }
      }
    }

    if ($chosen->type === EnvironmentType::Unknown) {
      return $this->applyFallback($chosen, $reason, $candidates, $overruled, $fallback, $failures);
    }
    return new Detection($chosen, $reason, $candidates, $overruled, FALSE, $fallback, $forced, $failures);
  }

  /**
   * Builds the settings.php candidate, if settings.php declares one.
   *
   * @param array<mixed> $settings
   *   The $settings['environment_guard'] array.
   */
  private function fromSettings(array $settings): ?Environment {
    $name = is_string($settings['environment'] ?? NULL) ? trim($settings['environment']) : '';
    $type = is_string($settings['type'] ?? NULL) ? EnvironmentType::tryFrom(strtolower(trim($settings['type']))) : NULL;
    if ($name === '' && $type === NULL) {
      return NULL;
    }
    if ($type === NULL) {
      $classifier = new NameClassifier(is_array($settings['types'] ?? NULL) ? $settings['types'] : []);
      $type = $classifier->classify($name);
    }
    if ($name === '') {
      $name = $type->value;
    }
    return new Environment($name, $type, 'settings', "\$settings['environment_guard']");
  }

  /**
   * Reads the fallback setting.
   *
   * @param array<mixed> $settings
   *   The $settings['environment_guard'] array.
   */
  private function fallback(array $settings): string {
    $fallback = is_string($settings['fallback'] ?? NULL) ? strtolower(trim($settings['fallback'])) : 'lockdown';
    $type = EnvironmentType::tryFrom($fallback);
    return ($type && $type !== EnvironmentType::Unknown) ? $fallback : 'lockdown';
  }

  /**
   * Applies the fallback to an environment whose type is unknown.
   *
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The unknown environment.
   * @param string $reason
   *   The reason so far.
   * @param list<\Drupal\environment_guard\Environment\Environment> $candidates
   *   Every candidate.
   * @param \Drupal\environment_guard\Environment\Environment|null $overruled
   *   The overruled candidate, if any.
   * @param string $fallback
   *   The fallback setting.
   * @param array<string, string> $failures
   *   Messages of detectors that failed, keyed by detector ID.
   */
  private function applyFallback(Environment $environment, string $reason, array $candidates, ?Environment $overruled, string $fallback, array $failures): Detection {
    if ($fallback === 'lockdown') {
      return new Detection($environment, $reason, $candidates, $overruled, FALSE, $fallback, FALSE, $failures);
    }
    return new Detection($environment->withType(EnvironmentType::from($fallback)), $reason, $candidates, $overruled, TRUE, $fallback, FALSE, $failures);
  }

}
