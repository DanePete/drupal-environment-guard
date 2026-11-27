<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates mail policies.
 */
final class EnvironmentGuardMailPolicyConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof EnvironmentGuardMailPolicyConstraint);
    if ($value === NULL) {
      return;
    }
    if (!is_array($value)) {
      throw new UnexpectedTypeException($value, 'array');
    }
    if (($value['mode'] ?? NULL) === 'reroute' && empty($value['reroute_to'])) {
      $this->context->buildViolation($constraint->message)
        ->atPath('reroute_to')
        ->addViolation();
    }
  }

}
