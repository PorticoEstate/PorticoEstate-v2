<?php

namespace App\Validation;

use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class Validator
{
    private static ?ValidatorInterface $validator = null;

    public static function clean(FieldRule $rule, $value, bool $required = true)
    {
        if ($value === null || $value === '' || $value === []) {
            if ($required) {
                throw new ValidationFailedException('Required.', 'required');
            }
            return '';
        }

        $clean = (string) $value;
        self::$validator ??= Validation::createValidator();
        if ($clean === '' || count(self::$validator->validate($clean, $rule->constraint())) > 0) {
            $message = strtr($rule->invalidMessage(), [
                '%value%' => htmlspecialchars($clean, ENT_QUOTES, 'UTF-8'),
            ]);
            throw new ValidationFailedException($message);
        }
        return $clean;
    }

    public static function check(FieldRule $rule, $value): array
    {
        try {
            self::clean($rule, $value, false);
            return [];
        } catch (ValidationFailedException $exception) {
            return [$exception->getMessage()];
        }
    }

    public static function cleanUpload($value): ValidatedUpload
    {
        if (!is_array($value) || ($value['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            throw new ValidationFailedException('Required.', 'required');
        }
        if (!isset($value['tmp_name'])) {
            throw new ValidationFailedException('Invalid.');
        }

        $error = $value['error'] ?? UPLOAD_ERR_OK;
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'File is too large (maximum is ' . ini_get('upload_max_filesize') . ' bytes).',
            UPLOAD_ERR_FORM_SIZE => 'File is too large (maximum is 0 bytes).',
            UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension.',
        ];
        if (isset($messages[$error])) {
            throw new ValidationFailedException($messages[$error]);
        }

        $path = (string) $value['tmp_name'];
        if ($path === '') {
            throw new ValidationFailedException('Invalid.');
        }
        self::$validator ??= Validation::createValidator();
        $violations = self::$validator->validate($path, new File());
        foreach ($violations as $violation) {
            if ($violation->getCode() !== File::EMPTY_ERROR) {
                throw new ValidationFailedException($violation->getMessage());
            }
        }
        return new ValidatedUpload((string) ($value['name'] ?? ''), $path);
    }
}
