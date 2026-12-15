<?php

declare(strict_types=1);

namespace Sync\Tests;

/** Builds throwaway CSV files for tests. */
final class CsvFixture
{
    public const HEADER = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /** @var list<string> */
    private static array $created = [];

    /** @param array<string,string> $overrides @return array<string,string> */
    public static function row(array $overrides = []): array
    {
        return array_merge([
            'email' => 'ana@example.com',
            'first_name' => 'Ana',
            'last_name' => 'Lee',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2025-03-01T09:00:00',
            'ends_at' => '2025-06-30T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2025-02-01T10:00:00',
        ], $overrides);
    }

    /** @param list<array<string,string>> $rows */
    public static function write(array $rows, string $delimiter = ',', string $prefix = ''): string
    {
        $path = self::tempPath();
        $h = fopen($path, 'wb');
        if ($prefix !== '') {
            fwrite($h, $prefix);
        }
        fputcsv($h, self::HEADER, $delimiter, '"', '');
        foreach ($rows as $overrides) {
            fputcsv($h, array_values(self::row($overrides)), $delimiter, '"', '');
        }
        fclose($h);
        return $path;
    }

    public static function writeRaw(string $content): string
    {
        $path = self::tempPath();
        file_put_contents($path, $content);
        return $path;
    }

    public static function cleanup(): void
    {
        foreach (self::$created as $p) {
            @unlink($p);
        }
        self::$created = [];
    }

    private static function tempPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sync_');
        self::$created[] = $path;
        return $path;
    }
}
