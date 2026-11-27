<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that a sequence lists each value once.
 *
 * A store or shipping method listed twice in a policy would make which row
 * applies depend on their order, so it is refused.
 */
#[Constraint(
  id: 'CommerceDeliveryPromiseUniqueValues',
  label: new TranslatableMarkup('Values listed once', [], ['context' => 'Validation']),
)]
class UniqueValuesConstraint extends SymfonyConstraint {

  /**
   * Constructs the constraint.
   *
   * @param mixed $options
   *   The options, as Symfony constraints take them.
   * @param string|null $key
   *   For a sequence of mappings, the key whose values must be unique.
   * @param string $message
   *   The violation message.
   * @param array<string>|null $groups
   *   The validation groups.
   * @param mixed $payload
   *   The payload.
   */
  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public ?string $key = NULL,
    public string $message = 'The value %value is listed more than once.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
