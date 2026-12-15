<?php

declare(strict_types=1);

namespace Sync\Tests;

use PHPUnit\Framework\Attributes\Group;

/** Proves the 200,000-row requirement under PHP's 128M memory_limit. Takes a little while. */
#[Group('slow')]
final class LargeFileTest extends DatabaseTestCase
{
    public function testTwoHundredThousandRowsImportUnder128MB(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sync_big_');
        $h = fopen($path, 'wb');
        fputcsv($h, CsvFixture::HEADER, ',', '"', '');
        for ($i = 1; $i <= 200_000; $i++) {
            fputcsv($h, [
                "user$i@example.com", 'Ana', 'Lee', 'CS' . ($i % 50), 'student',
                '2025-03-01T09:00:00', '2025-06-30T17:00:00', 'active', '2025-02-01T10:00:00',
            ], ',', '"', '');
        }
        fclose($h);

        $stderr = tempnam(sys_get_temp_dir(), 'sync_err_');
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__) . '/bin/sync', 'import', '--file', $path, '--format=json'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', $stderr, 'w']],
            $pipes
        );
        $code = proc_close($proc);
        $err = (string) file_get_contents($stderr);
        @unlink($path);
        @unlink($stderr);

        $this->assertSame(0, $code, "Import failed under 128M: $err");
        $this->assertSame(200_000, $this->countRows());
    }
}
