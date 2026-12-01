<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Validation\FieldRule;
use App\Validation\ValidationFailedException;
use App\Validation\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorBehaviourTest extends TestCase
{
    /**
     * @dataProvider values
     */
    public function testCharacterizedBehaviour(string $class, $value, bool $valid, $cleaned = null, array $options = []): void
    {
        $required = $options['required'] ?? true;
        unset($options['required']);
        $rule = match ($class) {
            'email' => FieldRule::email($options),
            'orgNumber' => FieldRule::orgNumber($options),
            'ssn' => FieldRule::ssn($options),
        };
        try {
            $result = $rule->clean($value, $required);
            self::assertTrue($valid, 'Expected validation to fail');
            self::assertSame($cleaned, $result);
        } catch (ValidationFailedException $e) {
            self::assertFalse($valid, 'Unexpected validation error: ' . $e->getMessage());
        }
    }

    /**
     * @dataProvider messageCases
     */
    public function testCharacterizedErrorMessages(FieldRule $rule, $value, string $message): void
    {
        try {
            $rule->clean($value);
            self::fail('Validator unexpectedly accepted input');
        } catch (ValidationFailedException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    public static function messageCases(): array
    {
        return [
            [FieldRule::email(), 'bad', 'Invalid.'],
            [FieldRule::orgNumber(), 'bad', '%field% contains an invalid organization number'],
            [FieldRule::ssn(), 'bad', '%field% contains an invalid Norwegian social security number (11 digits)'],
            [FieldRule::email([], ['invalid' => '%field%: %value%']), 'a<&', '%field%: a&lt;&amp;'],
            [FieldRule::email(), '', 'Required.'],
        ];
    }

    public function testCheckReturnsUntranslatedMessages(): void
    {
        $rule = FieldRule::email([], ['invalid' => '%field% is invalid']);
        self::assertSame([], Validator::check($rule, null));
        self::assertSame(['%field% is invalid'], Validator::check($rule, 'bad'));
    }

    public static function values(): array
    {
        return [
            'org placeholder' => ['orgNumber', '000000000', true, '000000000'],
            'org five digits' => ['orgNumber', '12345', true, '12345'],
            'org numeric cast' => ['orgNumber', 12345, true, '12345'],
            'org five zeros' => ['orgNumber', '00000', true, '00000'],
            'org six digits' => ['orgNumber', '123456', true, '123456'],
            'org six zeros' => ['orgNumber', '000000', true, '000000'],
            'org valid checksum' => ['orgNumber', '123456785', true, '123456785'],
            'org bad checksum' => ['orgNumber', '123456786', false],
            'org checksum ten' => ['orgNumber', '000000060', false],
            'org seven digits' => ['orgNumber', '1234567', false],
            'org eight digits' => ['orgNumber', '12345678', false],
            'org ten digits' => ['orgNumber', '1234567890', false],
            'org eleven digits' => ['orgNumber', '12345678901', false],
            'org whitespace' => ['orgNumber', ' 123456785', false],
            'org trailing space' => ['orgNumber', '123456785 ', false],
            'org newline quirk' => ['orgNumber', "12345\n", true, "12345\n"],
            'org newline bypasses checksum' => ['orgNumber', "123456786\n", true, "123456786\n"],
            'org letters' => ['orgNumber', '12345a', false],
            'org optional empty' => ['orgNumber', '', true, '', ['required' => false]],
            'org optional null' => ['orgNumber', null, true, '', ['required' => false]],
            'org required empty' => ['orgNumber', '', false],
            'email simple' => ['email', 'user@example.com', true, 'user@example.com'],
            'email subdomain and plus' => ['email', 'a+b@sub.example.COM', true, 'a+b@sub.example.COM'],
            'email trailing newline quirk' => ['email', "user@example.com\n", true, "user@example.com\n"],
            'email no tld' => ['email', 'user@example', false],
            'email whitespace' => ['email', 'user @example.com', false],
            'email double at' => ['email', 'a@@example.com', false],
            'email boolean false' => ['email', false, false],
            'ssn both controls valid' => ['ssn', '01010100050', true, '01010100050'],
            'ssn valid k2, wrong k1' => ['ssn', '01010100018', true, '01010100018'],
            'ssn h number' => ['ssn', '01410100017', true, '01410100017'],
            'ssn wrong k2' => ['ssn', '01010100012', false],
            'ssn six required' => ['ssn', '010101', false],
            'ssn six optional full' => ['ssn', '010101', false, null, ['full_required' => false]],
            'ssn day zero' => ['ssn', '00010100011', false],
            'ssn day 32' => ['ssn', '32010100011', false],
            'ssn d number' => ['ssn', '41010100011', false],
            'ssn month zero' => ['ssn', '01000100011', false],
            'ssn month 13' => ['ssn', '01130100011', false],
        ];
    }
}
