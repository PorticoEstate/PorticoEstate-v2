<?php

namespace App\Validation\Constraints;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class NorwegianSsnValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NorwegianSsn) {
            throw new UnexpectedTypeException($constraint, NorwegianSsn::class);
        }

        if (!preg_match('/^(0[1-9]|[12]\d|3[01])([04][1-9]|[15][0-2])\d{7}$/', $value)
            || !Mod11::valid($value)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
