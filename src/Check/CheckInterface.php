<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Check;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One part of the post-clone check.
 *
 * Register an implementation as a service tagged "environment_guard.check".
 * A check reads; it never changes anything.
 */
interface CheckInterface {

  /**
   * A machine name, such as "payment".
   */
  public function id(): string;

  /**
   * A human-readable name.
   */
  public function label(): TranslatableMarkup;

  /**
   * Runs the check.
   *
   * @return list<\Drupal\environment_guard\Check\Finding>
   *   The findings; an empty list when there is nothing to say.
   */
  public function run(): array;

}
