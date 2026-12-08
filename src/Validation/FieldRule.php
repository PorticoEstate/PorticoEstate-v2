<?php

namespace App\Validation;

use App\Validation\Constraints\NorwegianOrganizationNumber;
use App\Validation\Constraints\NorwegianSsn;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Regex;

final class FieldRule
{
    private function __construct(private Constraint $constraint, private string $message)
    {
    }

    public static function email(array $options = [], array $messages = []): self
    {
        self::validateArguments($options, $messages);
        return new self(new Regex('/^([^@\s]+)@((?:[-a-z0-9]+\.)+[a-z]{2,})$/i'), $messages['invalid'] ?? 'Invalid.');
    }

    public static function orgNumber(array $options = [], array $messages = []): self
    {
        self::validateArguments($options, $messages);
        return new self(new NorwegianOrganizationNumber(), $messages['invalid'] ?? '%field% contains an invalid organization number');
    }

    public static function ssn(array $options = [], array $messages = []): self
    {
        // The legacy full_required option did not change its 11-digit rule.
        self::validateArguments($options, $messages, ['full_required']);
        return new self(new NorwegianSsn(), $messages['invalid'] ?? '%field% contains an invalid Norwegian social security number (11 digits)');
    }

    private static function validateArguments(array $options, array $messages, array $allowedOptions = []): void
    {
        if (array_diff(array_keys($options), $allowedOptions) || array_diff(array_keys($messages), ['invalid'])) {
            throw new \InvalidArgumentException('Unsupported validation option or message.');
        }
    }

    public function clean($value, bool $required = true)
    {
        return Validator::clean($this, $value, $required);
    }

    public function constraint(): Constraint
    {
        return $this->constraint;
    }

    public function invalidMessage(): string
    {
        return $this->message;
    }
}
