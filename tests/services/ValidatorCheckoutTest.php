<?php

require_once __DIR__ . '/../../vendor/autoload.php';
use App\modules\bookingfrontend\services\applications\ApplicationService;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ValidatorCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('SRC_ROOT_PATH')) {
            define('SRC_ROOT_PATH', dirname(__DIR__, 2) . '/src');
        }
    }

    /**
     * @dataProvider organizationNumbers
     */
    public function testCheckoutOrganizationValidation(string $number, bool $valid): void
    {
        $data = $this->checkoutData('organization_number');
        $data['organizationNumber'] = $number;
        $errors = $this->validateCheckout($data);
        self::assertSame(!$valid, in_array('Invalid organization number', $errors, true));
    }

    public static function organizationNumbers(): array
    {
        return [
            ['12345', true],
            ['123456', true],
            ['000000000', true],
            ['123456785', true],
            ['123456786', false],
            ['1234567', false],
            ['12345678', false],
        ];
    }

    public function testCheckoutReportsInvalidEmailAndSsn(): void
    {
        $data = $this->checkoutData('ssn');
        $data['contactEmail'] = 'bad';
        $_POST['customer_ssn'] = '010101';
        try {
            $errors = $this->validateCheckout($data);
            self::assertContains('Invalid email format', $errors);
            self::assertContains('Invalid SSN', $errors);
        } finally {
            unset($_POST['customer_ssn']);
        }
    }

    private function checkoutData(string $customerType): array
    {
        return [
            'contactName' => 'Test',
            'contactEmail' => 'test@example.com',
            'contactPhone' => '12345678',
            'street' => 'Test',
            'zipCode' => '1234',
            'city' => 'Test',
            'organizerName' => 'Test',
            'customerType' => $customerType,
            'organizationNumber' => '',
            'organizationName' => 'Test',
            'eventTitle' => 'Test',
        ];
    }

    private function validateCheckout(array $data): array
    {
        $class = new ReflectionClass(ApplicationService::class);
        $service = $class->newInstanceWithoutConstructor();
        return $class->getMethod('validateCheckoutData')->invoke($service, $data);
    }
}
