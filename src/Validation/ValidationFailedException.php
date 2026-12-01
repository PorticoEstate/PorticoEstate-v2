<?php

namespace App\Validation;

final class ValidationFailedException extends \Exception
{
    public function __construct(string $message, private string $reason = 'invalid')
    {
        parent::__construct($message);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
