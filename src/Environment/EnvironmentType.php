<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The kinds of environment a policy can be written for.
 *
 * Policies are keyed by type rather than by name because names differ per
 * host (Pantheon "live", Acquia "prod", a branch name on Platform.sh) while
 * the question "is this a copy?" does not.
 */
enum EnvironmentType: string {

  case Production = 'production';
  case Staging = 'staging';
  case Development = 'development';
  case Local = 'local';
  case Unknown = 'unknown';

  /**
   * The types that carry a configurable policy.
   *
   * @return list<self>
   *   Staging, development and local.
   */
  public static function guarded(): array {
    return [self::Staging, self::Development, self::Local];
  }

  /**
   * Whether this is production.
   */
  public function isProduction(): bool {
    return $this === self::Production;
  }

  /**
   * A human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Production => new TranslatableMarkup('Production'),
      self::Staging => new TranslatableMarkup('Staging'),
      self::Development => new TranslatableMarkup('Development'),
      self::Local => new TranslatableMarkup('Local'),
      self::Unknown => new TranslatableMarkup('Unknown'),
    };
  }

}
