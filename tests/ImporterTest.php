<?php

declare(strict_types=1);

namespace Sync\Tests;

use Sync\Import\ImportException;
use Sync\Import\SchemaMissingException;

/** Needs PostgreSQL. Uses its own "sync_test" database. */
final class ImporterTest extends DatabaseTestCase
{
    public function testCreatesRowsWithNormalisedValuesStoredInUtc(): void
    {
        $path = CsvFixture::write([[
            'email' => 'ANA@Example.com',
            'first_name' => 'ANA',
            'last_name' => "o'brien",
            'starts_at' => '2025-07-01T09:00:00',
            'ends_at' => '2025-12-01T09:00:00',
        ]]);

        $this->assertSame([['line' => 1, 'action' => 'create', 'reason' => 'ok']], $this->runImport($path));

        $row = $this->pdo->query(
            "SELECT email, first_name, last_name,
                    to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS starts
             FROM enrolments"
        )->fetch();
        $this->assertSame('ana@example.com', $row['email']);
        $this->assertSame('Ana', $row['first_name']);
        $this->assertSame("O'Brien", $row['last_name']);
        $this->assertSame('2025-06-30 21:00:00', $row['starts']);
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $path = CsvFixture::write([
            ['email' => 'a@example.com'],
            ['email' => 'b@example.com'],
            ['email' => 'c@example.com', 'role' => 'teacher'],
        ]);

        $first = $this->runImport($path);
        $versionsBefore = $this->rowVersions();
        $second = $this->runImport($path);

        $this->assertSame(['create'], array_values(array_unique(array_column($first, 'action'))));
        $this->assertSame(['unchanged'], array_values(array_unique(array_column($second, 'action'))));
        // xmin changes whenever a row is rewritten, so equal values mean nothing was written.
        $this->assertSame($versionsBefore, $this->rowVersions());
        $this->assertSame(3, $this->countRows());
    }

    public function testOlderFileNeverOverwritesNewerStoredData(): void
    {
        $this->runImport(CsvFixture::write([['last_name' => 'Lee', 'source_updated_at' => '2025-02-01T10:00:00']]));

        $results = $this->runImport(CsvFixture::write([
            ['last_name' => 'Changed', 'source_updated_at' => '2025-01-01T10:00:00'],
        ]));

        $this->assertSame([['line' => 1, 'action' => 'skip', 'reason' => 'stale_source']], $results);
        $this->assertSame('Lee', $this->pdo->query('SELECT last_name FROM enrolments')->fetchColumn());
    }

    public function testNewerFileUpdatesStoredData(): void
    {
        $this->runImport(CsvFixture::write([['status' => 'active', 'source_updated_at' => '2025-02-01T10:00:00']]));

        $results = $this->runImport(CsvFixture::write([
            ['status' => 'suspended', 'source_updated_at' => '2025-03-01T10:00:00'],
        ]));

        $this->assertSame('update', $results[0]['action']);
        $this->assertSame('suspended', $this->pdo->query('SELECT status FROM enrolments')->fetchColumn());
    }

    public function testDryRunWritesNothing(): void
    {
        $results = $this->runImport(CsvFixture::write([[]]), false);

        $this->assertSame('create', $results[0]['action']);
        $this->assertSame(0, $this->countRows());
    }

    public function testDryRunWorksAgainstACompletelyEmptyDatabase(): void
    {
        $this->pdo->exec('DROP TABLE enrolments'); // not even the schema exists yet

        $results = $this->runImport(CsvFixture::write([[]]), false);

        $this->assertSame([['line' => 1, 'action' => 'create', 'reason' => 'ok']], $results);
    }

    public function testApplyWithoutSchemaGivesAClearError(): void
    {
        $this->pdo->exec('DROP TABLE enrolments');

        $this->expectException(SchemaMissingException::class);
        $this->expectExceptionMessage('create-schema');
        $this->runImport(CsvFixture::write([[]]));
    }

    public function testConflictingAndInvalidRowsAreNotWritten(): void
    {
        $path = CsvFixture::write([
            ['email' => 'ok@example.com'],
            ['email' => 'both@example.com', 'role' => 'student'],
            ['email' => 'both@example.com', 'role' => 'teacher'],
            ['email' => 'broken'],
        ]);

        $this->runImport($path);

        $this->assertSame(1, $this->countRows());
        $this->assertSame('ok@example.com', $this->pdo->query('SELECT email FROM enrolments')->fetchColumn());
    }

    public function testTwoImportsAtTheSameTimeDoNotCorruptData(): void
    {
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = ['email' => "user$i@example.com"];
        }
        $path = CsvFixture::write($rows);

        $a = $this->spawnCli($path);
        $b = $this->spawnCli($path);
        [$codeA, $outA] = $this->finish($a);
        [$codeB, $outB] = $this->finish($b);

        $this->assertSame(0, $codeA);
        $this->assertSame(0, $codeB);
        $this->assertSame(500, $this->countRows());

        // The advisory lock makes the imports take turns: exactly one of them did the creating.
        $created = 0;
        foreach ([$outA, $outB] as $out) {
            foreach (json_decode($out, true)['rows'] as $r) {
                $created += $r['action'] === 'create' ? 1 : 0;
            }
        }
        $this->assertSame(500, $created);
    }

    /** @return string */
    private function rowVersions(): string
    {
        return (string) $this->pdo->query("SELECT string_agg(xmin::text, ',' ORDER BY id) FROM enrolments")->fetchColumn();
    }

    /** @return array{resource, array<int, resource>} */
    private function spawnCli(string $file): array
    {
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/bin/sync', 'import', '--file', $file, '--format=json'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        return [$proc, $pipes];
    }

    /** @param array{resource, array<int, resource>} $p @return array{int, string} */
    private function finish(array $p): array
    {
        [$proc, $pipes] = $p;
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), (string) $out];
    }
}
