<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Environment\Detector;

use Drupal\environment_guard\Environment\Environment;
use Drupal\environment_guard\Environment\EnvironmentType;

/**
 * Recognizes a Tugboat preview.
 *
 * Every Tugboat preview is a copy built for review, so it is development.
 *
 * @see https://docs.tugboatqa.com/reference/environment-variables/
 */
final class TugboatDetector extends DetectorBase {

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'tugboat';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Tugboat';
  }

  /**
   * {@inheritdoc}
   */
  public function detect(): ?Environment {
    $id = $this->variables->get('TUGBOAT_PREVIEW_ID');
    if ($id === NULL) {
      return NULL;
    }
    $name = $this->variables->get('TUGBOAT_PREVIEW_NAME') ?? 'tugboat-' . $id;
    return $this->result($name, EnvironmentType::Development, 'TUGBOAT_PREVIEW_ID');
  }

}
