<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Validation\ValidationFailedException;
use App\Validation\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorUploadTest extends TestCase
{
    /**
     * @dataProvider uploadErrors
     */
    public function testCharacterizedUploadErrors($input, string $message, string $reason = 'invalid'): void
    {
        try {
            Validator::cleanUpload($input);
            self::fail('Validator unexpectedly accepted the upload');
        } catch (ValidationFailedException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame($reason, $error->getReason());
        }
    }

    public static function uploadErrors(): array
    {
        return [
            [null, 'Required.', 'required'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE], 'Required.', 'required'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 100], 'File is too large (maximum is ' . ini_get('upload_max_filesize') . ' bytes).'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_FORM_SIZE, 'size' => 100], 'File is too large (maximum is 0 bytes).'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 100], 'The uploaded file was only partially uploaded.'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_NO_TMP_DIR, 'size' => 100], 'Missing a temporary folder.'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_CANT_WRITE, 'size' => 100], 'Failed to write file to disk.'],
            [['tmp_name' => '', 'error' => UPLOAD_ERR_EXTENSION, 'size' => 100], 'File upload stopped by extension.'],
        ];
    }

    /**
     * @dataProvider fileContents
     */
    public function testValidatedUploadCanBeSaved(string $contents): void
    {
        $source = tempnam(sys_get_temp_dir(), 'validator-source-');
        $newDest = tempnam(sys_get_temp_dir(), 'validator-new-');
        try {
            file_put_contents($source, $contents);
            $input = ['tmp_name' => $source, 'name' => 'example.txt', 'size' => strlen($contents), 'error' => UPLOAD_ERR_OK];
            $new = Validator::cleanUpload($input);
            self::assertSame('example.txt', $new->getOriginalName());
            self::assertSame($newDest, $new->save($newDest));
            self::assertSame($contents, file_get_contents($newDest));
        } finally {
            unlink($source);
            unlink($newDest);
        }
    }

    public static function fileContents(): array
    {
        return [['sample'], ['']];
    }

    public function testMissingTemporaryFileIsRejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'validator-missing-');
        unlink($path);
        $this->expectException(ValidationFailedException::class);
        Validator::cleanUpload(['tmp_name' => $path, 'size' => 1]);
    }

    public function testSaveCreatesDestinationDirectory(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'validator-source-');
        $root = tempnam(sys_get_temp_dir(), 'validator-directory-');
        unlink($root);
        mkdir($root, 0700);
        $target = $root . '/nested/document.txt';
        try {
            file_put_contents($source, 'sample');
            $upload = Validator::cleanUpload(['tmp_name' => $source, 'name' => 'document.txt']);
            $upload->save($target);
            self::assertSame('sample', file_get_contents($target));
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
            if (is_dir(dirname($target))) {
                rmdir(dirname($target));
            }
            rmdir($root);
            unlink($source);
        }
    }
}
