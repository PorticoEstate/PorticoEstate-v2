<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Validation\ValidationFailedException;
use PHPUnit\Framework\TestCase;

final class ValidatorDocumentSettings
{
    public static string $filesDir;
    private static ?self $instance = null;
    private array $values = ['flags' => ['currentapp' => 'booking']];

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function get(string $key): array
    {
        return match ($key) {
            'server' => ['files_dir' => self::$filesDir],
            'user' => ['account_id' => 1],
            default => $this->values[$key] ?? [],
        };
    }

    public function set(string $key, array $value): void
    {
        $this->values[$key] = $value;
    }
}

final class ValidatorDocumentDb
{
    public string $join = '';
    public string $like = '';

    public static function getInstance(): self
    {
        return new self();
    }
}

final class ValidatorDocumentDb2 {}

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ValidatorDocumentFactoryTest extends TestCase
{
    public function testFactoryDocumentUploadUsesUmaskAndRejectsMissingFile(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'booking-document-');
        self::assertNotFalse($root);
        unlink($root);
        self::assertTrue(mkdir($root, 0700));
        $source = tempnam($root, 'upload-');
        self::assertNotFalse($source);
        $previousUmask = umask(0022);
        $target = $root . '/booking/application/42_example.txt';

        try {
            ValidatorDocumentSettings::$filesDir = $root;
            class_alias(ValidatorDocumentSettings::class, 'App\modules\phpgwapi\services\Settings');
            class_alias(ValidatorDocumentDb::class, 'App\Database\Db');
            class_alias(ValidatorDocumentDb2::class, 'App\Database\Db2');
            define('SRC_ROOT_PATH', realpath(__DIR__ . '/../../src'));
            define('PHPGW_SERVER_ROOT', SRC_ROOT_PATH . '/modules');
            require_once SRC_ROOT_PATH . '/helpers/LegacyObjectHandler.php';
            if (!function_exists('lang')) {
                function lang($message, ...$args): string { return $message; }
            }

            file_put_contents($source, 'upload test');
            $document = CreateObject('booking.sodocument_application');
            $errors = CreateObject('booking.errorstack');
            $validate = new ReflectionMethod($document, 'doValidate');
            $data = [
                'id' => 0,
                'name' => 'example.txt',
                'category' => 'other',
                'files' => ['name' => [
                    'name' => 'example.txt',
                    'tmp_name' => $source,
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                ]],
            ];
            $validate->invoke($document, $data, $errors);
            self::assertCount(0, $errors);
            $document->newFile->save($document->generate_filename(42, 'example.txt'));
            self::assertSame('upload test', file_get_contents($target));
            self::assertSame(0755, fileperms(dirname($target)) & 0777);

            unlink($source);
            $this->expectException(ValidationFailedException::class);
            $validate->invoke($document, $data, CreateObject('booking.errorstack'));
        } finally {
            umask($previousUmask);
            if (is_file($target)) {
                unlink($target);
            }
            if (is_dir($root . '/booking/application')) {
                rmdir($root . '/booking/application');
            }
            if (is_dir($root . '/booking')) {
                rmdir($root . '/booking');
            }
            if (is_file($source)) {
                unlink($source);
            }
            rmdir($root);
        }
    }
}
