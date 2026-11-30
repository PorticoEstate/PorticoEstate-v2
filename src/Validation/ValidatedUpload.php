<?php

namespace App\Validation;

final class ValidatedUpload
{
    public function __construct(private string $originalName, private string $tempName)
    {
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function save(string $file): string
    {
        if ($file === '' || ($file[0] !== '/' && $file[0] !== '\\'
            && !(strlen($file) > 3 && ctype_alpha($file[0]) && $file[1] === ':' && ($file[2] === '\\' || $file[2] === '/')))) {
            throw new \RuntimeException('You must give a "path" when you give a relative file name.');
        }

        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Failed to create file upload directory "%s".', $directory));
        }
        if (!is_writable($directory)) {
            throw new \RuntimeException(sprintf('File upload path "%s" is not writable.', $directory));
        }
        if (!copy($this->tempName, $file)) {
            throw new \RuntimeException(sprintf('Failed to save uploaded file "%s".', $file));
        }
        if (!chmod($file, 0666)) {
            throw new \RuntimeException(sprintf('Failed to set permissions on uploaded file "%s".', $file));
        }
        return $file;
    }
}
