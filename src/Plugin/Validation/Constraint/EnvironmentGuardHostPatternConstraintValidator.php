<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Plugin\Validation\Constraint;

use Drupal\environment_guard\Policy\HostMatcher;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates host patterns.
 */
final class EnvironmentGuardHostPatternConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof EnvironmentGuardHostPatternConstraint);
    if ($value === NULL) {
      return;
    }
    if (!is_string($value)) {
      throw new UnexpectedTypeException($value, 'string');
    }
    if (!HostMatcher::isValidPattern($value)) {
      $this->context->addViolation($constraint->message, ['%value' => $value]);
    }
  }

}
