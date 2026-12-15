<?php

declare(strict_types=1);

namespace Sync\Http;

use Generator;
use RuntimeException;

final class PreviewStore
{
    private string $directory;

    public function __construct()
    {
        $this->directory = getenv('PREVIEW_STORAGE') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sync-previews';
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create preview storage.');
        }
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function saveUpload(string $temporaryPath, string $id): void
    {
        if (!move_uploaded_file($temporaryPath, $this->uploadPath($id))) {
            throw new HttpException(400, 'Could not save uploaded CSV file.');
        }
    }

    public function uploadPath(string $id): string
    {
        return $this->filePath($id, 'csv');
    }

    public function rowsPath(string $id): string
    {
        return $this->filePath($id, 'jsonl');
    }

    public function hasUpload(string $id): bool
    {
        return is_file($this->uploadPath($id));
    }

    /** @return Generator<int, array{line:int, action:string, reason:string, raw:list<string>}> */
    public function rows(string $id): Generator
    {
        $handle = fopen($this->rowsPath($id), 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read stored preview.');
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($row)) {
                    throw new RuntimeException('Stored preview contains an invalid row.');
                }
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    private function filePath(string $id, string $extension): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            throw new HttpException(404, 'Preview not found.');
        }
        return $this->directory . DIRECTORY_SEPARATOR . $id . '.' . $extension;
    }
}
