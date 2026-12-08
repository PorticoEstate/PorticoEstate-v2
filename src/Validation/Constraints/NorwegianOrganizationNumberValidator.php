<?php

namespace App\Validation\Constraints;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class NorwegianOrganizationNumberValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NorwegianOrganizationNumber) {
            throw new UnexpectedTypeException($constraint, NorwegianOrganizationNumber::class);
        }

        if (!preg_match('/(^\d{9}$)|(^\d{6}$)|(^\d{5}$)/', $value)
            || (strlen($value) === 9 && $value !== '000000000' && !Mod11::valid($value))) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
