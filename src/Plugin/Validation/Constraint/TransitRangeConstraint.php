<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks a transit time: both ends or neither, and the fewest days first.
 */
#[Constraint(
  id: 'CommerceDeliveryPromiseTransitRange',
  label: new TranslatableMarkup('Transit time range', [], ['context' => 'Validation']),
)]
class TransitRangeConstraint extends SymfonyConstraint {

  /**
   * Constructs the constraint.
   *
   * @param mixed $options
   *   The options, as Symfony constraints take them.
   * @param string $incompleteMessage
   *   The message when only one end is given.
   * @param string $reversedMessage
   *   The message when the fewest days exceed the most.
   * @param array<string>|null $groups
   *   The validation groups.
   * @param mixed $payload
   *   The payload.
   */
  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public string $incompleteMessage = 'Give both the fewest and the most days in transit, or neither.',
    public string $reversedMessage = 'The fewest days in transit (%min) cannot be more than the most (%max).',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
