<?php

declare(strict_types=1);

namespace Sync\Tests;

use PHPUnit\Framework\TestCase;
use Sync\Import\CsvReader;
use Sync\Import\ImportException;
use Sync\Import\Planner;

/** File-level behaviour: everything the dry run can decide without a database. */
final class PlannerTest extends TestCase
{
    protected function tearDown(): void
    {
        CsvFixture::cleanup();
    }

    /** @return list<array{int,string,string}> */
    private function plan(string $path): array
    {
        $out = [];
        foreach ((new Planner())->plan($path) as $p) {
            $out[] = [$p->line, $p->action, $p->reason];
        }
        return $out;
    }

    public function testValidRowsAreCreated(): void
    {
        $path = CsvFixture::write([
            ['email' => 'a@example.com'],
            ['email' => 'b@example.com'],
        ]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'create', 'ok']], $this->plan($path));
    }

    public function testLaterDuplicateIsSkippedAndFirstWins(): void
    {
        $path = CsvFixture::write([[], []]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'skip', 'duplicate_in_file']], $this->plan($path));
    }

    public function testLaterRowWithNewerTimestampIsStillADuplicate(): void
    {
        $path = CsvFixture::write([
            ['source_updated_at' => '2025-02-01T10:00:00'],
            ['source_updated_at' => '2025-05-01T10:00:00'],
        ]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'skip', 'duplicate_in_file']], $this->plan($path));
    }

    public function testLaterRowWithOlderTimestampIsStale(): void
    {
        $path = CsvFixture::write([
            ['source_updated_at' => '2025-02-01T10:00:00'],
            ['source_updated_at' => '2025-01-01T10:00:00'],
        ]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'skip', 'stale_source']], $this->plan($path));
    }

    public function testDifferentRolesForSamePersonAndCourseAreAllConflicts(): void
    {
        $path = CsvFixture::write([
            ['role' => 'student'],
            ['role' => 'teacher'],
        ]);

        $this->assertSame(
            [[1, 'conflict', 'role_conflict_in_file'], [2, 'conflict', 'role_conflict_in_file']],
            $this->plan($path)
        );
    }

    public function testConflictTakesPrecedenceOverDuplicate(): void
    {
        $path = CsvFixture::write([
            ['role' => 'student'],
            ['role' => 'student'],
            ['role' => 'teacher'],
        ]);

        $this->assertSame(
            array_fill(0, 3, 'role_conflict_in_file'),
            array_column($this->plan($path), 2)
        );
    }

    public function testSamePersonInDifferentCoursesIsFine(): void
    {
        $path = CsvFixture::write([
            ['course_code' => 'CS101'],
            ['course_code' => 'CS102', 'role' => 'teacher'],
        ]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'create', 'ok']], $this->plan($path));
    }

    public function testEmailCaseDoesNotCreateASecondPerson(): void
    {
        $path = CsvFixture::write([
            ['email' => 'ANA@example.com'],
            ['email' => 'ana@example.com'],
        ]);

        $this->assertSame([[1, 'create', 'ok'], [2, 'skip', 'duplicate_in_file']], $this->plan($path));
    }

    public function testInvalidRowsTakeNoPartInDuplicateChecks(): void
    {
        // Row 1 is invalid, so row 2 is the first *valid* occurrence and must be created.
        $path = CsvFixture::write([
            ['starts_at' => 'nope'],
            [],
        ]);

        $this->assertSame([[1, 'skip', 'bad_date'], [2, 'create', 'ok']], $this->plan($path));
    }

    public function testInvalidRowsTakeNoPartInRoleConflicts(): void
    {
        $path = CsvFixture::write([
            ['role' => 'teacher', 'starts_at' => '2025-06-30T17:00:00', 'ends_at' => '2025-03-01T09:00:00'],
            ['role' => 'student'],
        ]);

        $this->assertSame([[1, 'skip', 'ends_before_start'], [2, 'create', 'ok']], $this->plan($path));
    }

    public function testRowWithWrongColumnCountIsReportedWithItsLine(): void
    {
        $header = implode(',', CsvFixture::HEADER);
        $path = CsvFixture::writeRaw($header . "\nana@example.com,Ana\n");

        $this->assertSame([[1, 'skip', 'missing_field']], $this->plan($path));
    }

    public function testBlankLinesAreSkippedAndNotCounted(): void
    {
        $header = implode(',', CsvFixture::HEADER);
        $row = implode(',', array_values(CsvFixture::row()));
        $path = CsvFixture::writeRaw("$header\n\n$row\n\n\n");

        $this->assertSame([[1, 'create', 'ok']], $this->plan($path));
    }

    public function testSemicolonDelimitedFileWithBomIsRead(): void
    {
        $path = CsvFixture::write([[]], ';', "\xEF\xBB\xBF");

        $this->assertSame([[1, 'create', 'ok']], $this->plan($path));
    }

    public function testHeaderNamesAreCaseAndWhitespaceInsensitive(): void
    {
        $header = ' Email , FIRST_NAME,Last_Name,course_code,ROLE,starts_at,ends_at,status,source_updated_at';
        $row = implode(',', array_values(CsvFixture::row()));
        $path = CsvFixture::writeRaw("$header\n$row\n");

        $this->assertSame([[1, 'create', 'ok']], $this->plan($path));
    }

    public function testMissingColumnStopsTheImport(): void
    {
        $path = CsvFixture::writeRaw("email,first_name\nana@example.com,Ana\n");

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('course_code');
        new CsvReader($path);
    }

    public function testMissingFileStopsTheImport(): void
    {
        $this->expectException(ImportException::class);
        new CsvReader('/definitely/not/here.csv');
    }

    public function testEmptyFileStopsTheImport(): void
    {
        $this->expectException(ImportException::class);
        new CsvReader(CsvFixture::writeRaw(''));
    }
}
