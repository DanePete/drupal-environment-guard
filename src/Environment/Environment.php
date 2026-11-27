<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

/**
 * One answer to "which environment is this?".
 *
 * Detectors produce these, and the resolver picks one of them. The source is
 * kept so the status report can say where the answer came from, which is the
 * first thing anyone asks after a surprising result.
 */
final class Environment {

  /**
   * Constructs an Environment.
   *
   * @param string $name
   *   The environment's own name, such as "live", "pr-42" or "ddev".
   * @param \Drupal\environment_guard\Environment\EnvironmentType $type
   *   What kind of environment it is.
   * @param string $source
   *   The machine name of what decided it: a detector ID, "settings" or
   *   "fallback".
   * @param string $variable
   *   The environment variable or settings key that was read, for reports.
   */
  public function __construct(
    public readonly string $name,
    public readonly EnvironmentType $type,
    public readonly string $source,
    public readonly string $variable = '',
  ) {}

  /**
   * Whether this is production.
   */
  public function isProduction(): bool {
    return $this->type->isProduction();
  }

  /**
   * Returns a copy with another type, keeping the name and source.
   */
  public function withType(EnvironmentType $type): self {
    return new self($this->name, $type, $this->source, $this->variable);
  }

  /**
   * A stable string identifying the environment, for cache keys.
   */
  public function key(): string {
    return $this->type->value . ':' . $this->name;
  }

}
