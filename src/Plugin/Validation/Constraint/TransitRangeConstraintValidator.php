<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the CommerceDeliveryPromiseTransitRange constraint.
 */
class TransitRangeConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof TransitRangeConstraint);
    if (!is_array($value)) {
      return;
    }
    $min = $value['min'] ?? NULL;
    $max = $value['max'] ?? NULL;
    if (($min === NULL) !== ($max === NULL)) {
      $this->context->buildViolation($constraint->incompleteMessage)
        ->atPath($min === NULL ? 'min' : 'max')
        ->addViolation();
      return;
    }
    if (is_int($min) && is_int($max) && $min > $max) {
      $this->context->buildViolation($constraint->reversedMessage, ['%min' => $min, '%max' => $max])
        ->atPath('min')
        ->addViolation();
    }
  }

}
