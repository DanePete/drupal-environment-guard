<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How serious a finding is.
 */
enum Severity: string {

  case Ok = 'ok';
  case Info = 'info';
  case Warning = 'warning';
  case Error = 'error';

  /**
   * Ordering weight; higher is worse.
   */
  public function weight(): int {
    return match ($this) {
      self::Ok => 0,
      self::Info => 1,
      self::Warning => 2,
      self::Error => 3,
    };
  }

  /**
   * The matching status report severity.
   */
  public function requirementSeverity(): RequirementSeverity {
    return match ($this) {
      self::Ok => RequirementSeverity::OK,
      self::Info => RequirementSeverity::Info,
      self::Warning => RequirementSeverity::Warning,
      self::Error => RequirementSeverity::Error,
    };
  }

  /**
   * A label, so severity is never shown by color alone.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Ok => new TranslatableMarkup('OK'),
      self::Info => new TranslatableMarkup('Info'),
      self::Warning => new TranslatableMarkup('Warning'),
      self::Error => new TranslatableMarkup('Danger'),
    };
  }

}
