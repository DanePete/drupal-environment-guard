<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * The resolver's decision and the evidence behind it.
 *
 * Everything the status report and the post-clone check need to explain the
 * answer: which candidate won, why, and which candidates disagreed.
 */
final class Detection {

  /**
   * The answer came from $settings['environment_guard'].
   */
  public const REASON_SETTINGS = 'settings';

  /**
   * The answer came from a platform or tool detector.
   */
  public const REASON_PLATFORM = 'platform';

  /**
   * A production claim was overruled by a non-production platform.
   */
  public const REASON_OVERRULED = 'overruled';

  /**
   * Nothing identified the environment; the fallback applies.
   */
  public const REASON_FALLBACK = 'fallback';

  /**
   * Constructs a Detection.
   *
   * @param \Drupal\environment_guard\Environment\Environment $environment
   *   The environment in force, with the fallback type applied if any.
   * @param string $reason
   *   One of the REASON_* constants.
   * @param list<\Drupal\environment_guard\Environment\Environment> $candidates
   *   Every answer found, the settings one first, then detectors by priority.
   * @param \Drupal\environment_guard\Environment\Environment|null $overruled
   *   The production claim that was overruled, if any.
   * @param bool $fallbackApplied
   *   Whether the type came from the fallback setting.
   * @param string $fallback
   *   The configured fallback: "lockdown" or an environment type value.
   * @param bool $forced
   *   Whether $settings['environment_guard']['force'] was in effect.
   * @param array<string, string> $failures
   *   Messages of detectors that threw and were ignored, by detector ID.
   */
  public function __construct(
    public readonly Environment $environment,
    public readonly string $reason,
    public readonly array $candidates,
    public readonly ?Environment $overruled = NULL,
    public readonly bool $fallbackApplied = FALSE,
    public readonly string $fallback = 'lockdown',
    public readonly bool $forced = FALSE,
    public readonly array $failures = [],
  ) {}

  /**
   * Whether the most protective built-in policy is in force.
   */
  public function isLockdown(): bool {
    return $this->environment->type === EnvironmentType::Unknown;
  }

  /**
   * Candidates that disagree with the result about being production.
   *
   * @return list<\Drupal\environment_guard\Environment\Environment>
   *   The disagreeing candidates.
   */
  public function disagreements(): array {
    $production = $this->environment->isProduction();
    return array_values(array_filter(
      $this->candidates,
      static fn (Environment $candidate): bool => $candidate->type !== EnvironmentType::Unknown && $candidate->isProduction() !== $production,
    ));
  }

}
