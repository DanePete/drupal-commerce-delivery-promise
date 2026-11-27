<?php

declare(strict_types=1);

namespace Drupal\commerce_delivery_promise\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the CommerceDeliveryPromiseUniqueValues constraint.
 */
class UniqueValuesConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof UniqueValuesConstraint);
    if (!is_array($value)) {
      return;
    }
    $seen = [];
    foreach ($value as $delta => $item) {
      $candidate = $constraint->key === NULL ? $item : (is_array($item) ? ($item[$constraint->key] ?? NULL) : NULL);
      if (!is_scalar($candidate)) {
        continue;
      }
      $candidate = (string) $candidate;
      if (isset($seen[$candidate])) {
        $this->context->buildViolation($constraint->message, ['%value' => $candidate])
          ->atPath($constraint->key === NULL ? (string) $delta : $delta . '.' . $constraint->key)
          ->addViolation();
      }
      $seen[$candidate] = TRUE;
    }
  }

}
