<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\NameClassifier;

/**
 * Reads a variable the site names in settings.php.
 *
 * For hosts without a built-in detector:
 * @code
 * $settings['environment_guard']['variable'] = 'APP_ENV';
 * @endcode
 * The value is classified by name ("prod", "staging", ...) or through
 * $settings['environment_guard']['types']. An unrecognized value is unknown,
 * so the fail-safe applies instead of a guess.
 */
final class CustomVariableDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'variable';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'settings.php variable';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $settings = Settings::get('environment_guard', []);
    $variable = is_array($settings) ? ($settings['variable'] ?? NULL) : NULL;
    if (!is_string($variable) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $variable) !== 1) {
      return NULL;
    }
    $name = $this->variables->get($variable);
    if ($name === NULL) {
      return NULL;
    }
    $classifier = new NameClassifier(is_array($settings['types'] ?? NULL) ? $settings['types'] : []);
    return $this->result($name, $classifier->classify($name), $variable);
  }

}
