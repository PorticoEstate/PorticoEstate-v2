<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Validation\FieldRule;
use PHPUnit\Framework\TestCase;

final class ValidatorSharedLoopPhpgw
{
    public static function import_class($class): void {}
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ValidatorSharedLoopsTest extends TestCase
{
    protected function setUp(): void
    {
        class_alias(ValidatorSharedLoopPhpgw::class, 'phpgw');
        if (!function_exists('include_class')) {
            function include_class(...$args): void {}
        }
        if (!function_exists('lang')) {
            function lang($message, ...$args): string { return 'translated:' . $message; }
        }
        require_once __DIR__ . '/../../src/modules/booking/inc/class.errorstack.inc.php';
        require_once __DIR__ . '/../../src/modules/booking/inc/class.socommon.inc.php';
        require_once __DIR__ . '/../../src/modules/phpgwapi/inc/model/class.model.inc.php';
        require_once __DIR__ . '/../../src/modules/rental/inc/model/class.model.inc.php';
    }

    /**
     * @dataProvider implementations
     */
    public function testOptionalAndInvalidFields(string $class): void
    {
        $rule = FieldRule::email([], ['invalid' => '%field% is invalid']);
        $fields = ['email' => ['type' => 'string', 'required' => false, 'validator' => $rule]];

        self::assertSame([], $this->validateField($class, $fields, ['email' => '']));
        self::assertSame(
            ['email' => $class === 'booking_socommon' ? ['translated:email is invalid'] : 'translated:email is invalid'],
            $this->validateField($class, $fields, ['email' => 'not-an-email'])
        );
    }

    public function testBookingNestedErrorPath(): void
    {
        $rule = FieldRule::email([], ['invalid' => '%field% is invalid']);
        $fields = ['contacts' => [
            'required' => false,
            'manytomany' => ['column' => ['email' => ['type' => 'string', 'required' => false, 'validator' => $rule]]],
        ]];
        self::assertSame(
            ['contacts[0][email]' => ['translated:contacts[0][email] is invalid']],
            $this->validateField('booking_socommon', $fields, ['contacts' => [['email' => 'invalid']]])
        );
    }

    public static function implementations(): array
    {
        return [['booking_socommon'], ['phpgwapi_model'], ['rental_model']];
    }

    private function validateField(string $class, array $fields, array $values): array
    {
        if ($class === 'booking_socommon') {
            $model = new class extends booking_socommon {
                public function __construct() {}
            };
            $entity = $values;
            $errors = new booking_errorstack();
        } else {
            $model = $class === 'phpgwapi_model'
                ? new class extends phpgwapi_model {
                    public function __construct() {}
                    public function serialize() {}
                }
                : new class extends rental_model {
                    public function __construct() {}
                    public function serialize() {}
                };
            $entity = new class($values) {
                public function __construct(private array $values) {}
                public function get_field($field) { return $this->values[$field] ?? null; }
            };
            $errors = [];
        }
        $method = new ReflectionMethod($class, '_validate');
        $method->invokeArgs($model, [$entity, $fields, &$errors]);
        return (array) $errors;
    }
}
