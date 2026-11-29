<?php

namespace App\Validation\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * Preserves legacy internal/foreign identifiers: five and six digits and
 * the placeholder 000000000 are deliberately accepted.
 */
final class NorwegianOrganizationNumber extends Constraint
{
    public string $message = 'Invalid organization number.';
}
