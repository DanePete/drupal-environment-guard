<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Policy;

/**
 * A list of names with "*" wildcards, matched case-insensitively.
 *
 * Used for module names, queue IDs, route names and email addresses. Exact
 * entries are looked up in a hash so long lists stay cheap; only entries with
 * a wildcard are compiled to regular expressions.
 */
final class PatternList {

  /**
   * Exact entries, lower case, as keys.
   *
   * @var array<string, true>
   */
  private array $exact = [];

  /**
   * Compiled wildcard entries.
   *
   * @var list<string>
   */
  private array $wildcards = [];

  /**
   * The patterns as given, trimmed and without empties or duplicates.
   *
   * @var list<string>
   */
  private array $patterns = [];

  /**
   * Constructs a PatternList.
   *
   * @param array<mixed> $patterns
   *   The patterns. Non-strings and empty strings are ignored.
   */
  public function __construct(array $patterns) {
    foreach ($patterns as $pattern) {
      if (!is_string($pattern) || ($pattern = trim($pattern)) === '') {
        continue;
      }
      $key = mb_strtolower($pattern);
      if (in_array($pattern, $this->patterns, TRUE)) {
        continue;
      }
      $this->patterns[] = $pattern;
      if (str_contains($key, '*')) {
        $this->wildcards[] = '/^' . str_replace('\*', '.*', preg_quote($key, '/')) . '$/u';
      }
      else {
        $this->exact[$key] = TRUE;
      }
    }
  }

  /**
   * Whether a subject matches any pattern.
   */
  public function matches(string $subject): bool {
    $subject = mb_strtolower($subject);
    if (isset($this->exact[$subject])) {
      return TRUE;
    }
    foreach ($this->wildcards as $regex) {
      if (preg_match($regex, $subject) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether the list is empty.
   */
  public function isEmpty(): bool {
    return $this->patterns === [];
  }

  /**
   * The patterns.
   *
   * @return list<string>
   *   Trimmed, de-duplicated patterns.
   */
  public function all(): array {
    return $this->patterns;
  }

}
