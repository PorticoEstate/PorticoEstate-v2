<?php

namespace App\Validation\Constraints;

use Symfony\Component\Validator\Constraint;

final class NorwegianSsn extends Constraint
{
    public string $message = 'Invalid Norwegian social security number.';
}
