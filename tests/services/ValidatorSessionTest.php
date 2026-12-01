<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\modules\bookingfrontend\helpers\UserHelper;
use PHPUnit\Framework\TestCase;

final class ValidatorSessionCache
{
    public static $value;

    public static function session_get($module, $key)
    {
        if ($module !== 'bookingfrontend' || $key !== UserHelper::ORGNR_SESSION_KEY) {
            throw new LogicException('Unexpected session lookup.');
        }
        return self::$value;
    }
}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ValidatorSessionTest extends TestCase
{
    /**
     * @dataProvider organizationNumbers
     */
    public function testSessionOrganizationValidation($value, $expected): void
    {
        class_alias(ValidatorSessionCache::class, 'App\modules\phpgwapi\services\Cache');
        ValidatorSessionCache::$value = $value;
        $class = new ReflectionClass(UserHelper::class);
        $helper = $class->newInstanceWithoutConstructor();
        $class->getProperty('module')->setValue($helper, 'bookingfrontend');

        self::assertSame($expected, $class->getMethod('get_user_orgnr_from_session')->invoke($helper));
    }

    public static function organizationNumbers(): array
    {
        return [
            ['12345', '12345'],
            ['123456', '123456'],
            ['000000000', '000000000'],
            ['123456785', '123456785'],
            ['123456786', null],
            [null, null],
        ];
    }
}
