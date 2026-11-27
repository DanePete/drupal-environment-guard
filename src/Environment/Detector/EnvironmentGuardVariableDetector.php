<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\Core\Site\Settings;
use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;
use Drupal\environment_guard\Environment\NameClassifier;

/**
 * Reads ENVIRONMENT_GUARD_ENVIRONMENT and ENVIRONMENT_GUARD_TYPE.
 *
 * The way to declare an environment on hosts no built-in detector knows,
 * such as Docker, Kubernetes, a plain server or a CI runner, without
 * editing settings.php: set the variable in the container, the pod spec,
 * the PHP-FPM pool (env[ENVIRONMENT_GUARD_ENVIRONMENT] = live) or the web
 * server (fastcgi_param, SetEnv). The name is the module's own, so a
 * generic APP_ENV copied from another project's .env file cannot declare an
 * environment by accident.
 */
final class EnvironmentGuardVariableDetector extends DetectorBase {

  /**
   * The variable that names the environment.
   */
  public const NAME = 'ENVIRONMENT_GUARD_ENVIRONMENT';

  /**
   * The variable that gives its type, when the name does not.
   */
  public const TYPE = 'ENVIRONMENT_GUARD_TYPE';

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'environment_guard_variable';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return self::NAME;
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $name = $this->variables->get(self::NAME);
    $type_name = $this->variables->get(self::TYPE);
    if ($name === NULL && $type_name === NULL) {
      return NULL;
    }
    $type = $type_name !== NULL ? EnvironmentType::tryFrom(strtolower($type_name)) : NULL;
    if ($type === NULL) {
      $settings = Settings::get('environment_guard', []);
      $types = is_array($settings) && is_array($settings['types'] ?? NULL) ? $settings['types'] : [];
      $type = (new NameClassifier($types))->classify($name ?? '');
    }
    return $this->result($name ?? $type->value, $type, $type_name !== NULL && $name === NULL ? self::TYPE : self::NAME);
  }

}
