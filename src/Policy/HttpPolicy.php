<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * The outbound HTTP part of a policy.
 */
final class HttpPolicy {

  /**
   * Hosts that may be called in allowlist mode.
   */
  public readonly HostMatcher $allowed;

  /**
   * Hosts that may never be called.
   */
  public readonly HostMatcher $denied;

  /**
   * Constructs an HttpPolicy.
   *
   * @param \Drupal\environment_guard\Policy\HttpMode $mode
   *   The mode.
   * @param list<string> $allowedHosts
   *   Host patterns allowed in allowlist mode.
   * @param list<string> $deniedHosts
   *   Host patterns always refused.
   */
  public function __construct(
    public readonly HttpMode $mode,
    public readonly array $allowedHosts = [],
    public readonly array $deniedHosts = [],
  ) {
    $this->allowed = new HostMatcher($allowedHosts);
    $this->denied = new HostMatcher($deniedHosts);
  }

  /**
   * Whether a host may be called.
   */
  public function allows(string $host): bool {
    return match ($this->mode) {
      HttpMode::Allow => TRUE,
      HttpMode::Denylist => !$this->denied->matches($host),
      HttpMode::Allowlist => !$this->denied->matches($host) && $this->allowed->matches($host),
    };
  }

}
