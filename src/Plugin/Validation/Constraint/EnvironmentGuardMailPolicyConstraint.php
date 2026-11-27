<?php

declare(strict_types=1);

namespace Drupal\environment_guard\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that a mail policy set to reroute has an address to reroute to.
 *
 * Without one, mail would silently go nowhere; the guard blocks it instead,
 * but saving such a policy is refused so the mistake is caught at once.
 */
#[Constraint(
  id: 'EnvironmentGuardMailPolicy',
  label: new TranslatableMarkup('Environment Guard mail policy', [], ['context' => 'Validation']),
)]
final class EnvironmentGuardMailPolicyConstraint extends SymfonyConstraint {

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
    public string $message = 'Rerouting mail needs at least one address to reroute to.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
