<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that a string is an Environment Guard host pattern.
 *
 * @see \Drupal\environment_guard\Policy\HostMatcher::isValidPattern()
 */
#[Constraint(
  id: 'EnvironmentGuardHostPattern',
  label: new TranslatableMarkup('Environment Guard host pattern', [], ['context' => 'Validation']),
)]
final class EnvironmentGuardHostPatternConstraint extends SymfonyConstraint {

  /**
   * Constructs the constraint.
   *
   * @param mixed $options
   *   Options.
   * @param string $message
   *   The violation message.
   * @param array<string>|null $groups
   *   Groups.
   * @param mixed $payload
   *   Payload.
   */
  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public string $message = '%value is not a host pattern.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
