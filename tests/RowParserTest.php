<?php

declare(strict_types=1);

namespace Sync\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sync\Import\CsvReader;
use Sync\Import\RowParser;

final class RowParserTest extends TestCase
{
    private RowParser $parser;

    protected function setUp(): void
    {
        $this->parser = new RowParser();
    }

    public function testValidRowIsAccepted(): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row());

        $this->assertSame('ok', $reason);
        $this->assertNotNull($row);
    }

    public function testEmailIsLowercased(): void
    {
        [$row] = $this->parser->parse(CsvFixture::row(['email' => 'ANA@Example.COM']));

        $this->assertSame('ana@example.com', $row['email']);
    }

    #[DataProvider('badEmails')]
    public function testInvalidEmailIsRejected(string $email): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row(['email' => $email]));

        $this->assertNull($row);
        $this->assertSame('invalid_email', $reason);
    }

    /** @return array<string, array{string}> */
    public static function badEmails(): array
    {
        return [
            'no at sign' => ['not-an-email'],
            'no domain' => ['ana@'],
            'no local part' => ['@example.com'],
            'space inside' => ['an a@example.com'],
        ];
    }

    #[DataProvider('names')]
    public function testNamesAreNormalised(string $input, string $expected): void
    {
        [$row] = $this->parser->parse(CsvFixture::row(['first_name' => $input]));

        $this->assertSame($expected, $row['first_name']);
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'all caps' => ['ANA', 'Ana'],
            'all lower' => ['ana', 'Ana'],
            'extra spaces' => ['mary    jane', 'Mary Jane'],
            'hyphen' => ['MARY-JANE', 'Mary-Jane'],
            'apostrophe upper' => ["O'BRIEN", "O'Brien"],
            'apostrophe lower' => ["o'brien", "O'Brien"],
            'mixed case is left alone' => ['McDonald', 'McDonald'],
            'mixed case, spaces collapsed' => ['van   der Berg', 'van der Berg'],
        ];
    }

    public function testWinterTimeIsConvertedToUtc(): void
    {
        // Pacific/Auckland is UTC+12 in July (NZST).
        [$row] = $this->parser->parse(CsvFixture::row([
            'starts_at' => '2025-07-01T09:00:00',
            'ends_at' => '2025-12-01T09:00:00',
        ]));

        $this->assertSame('2025-06-30 21:00:00', $this->utc($row['starts_at']));
    }

    public function testSummerTimeIsConvertedToUtc(): void
    {
        // Pacific/Auckland is UTC+13 in January (NZDT).
        [$row] = $this->parser->parse(CsvFixture::row([
            'starts_at' => '2025-01-15T09:00:00',
            'ends_at' => '2025-02-15T09:00:00',
        ]));

        $this->assertSame('2025-01-14 20:00:00', $this->utc($row['starts_at']));
    }

    public function testSecondsAreOptional(): void
    {
        [$a] = $this->parser->parse(CsvFixture::row(['starts_at' => '2025-03-01T09:00']));
        [$b] = $this->parser->parse(CsvFixture::row(['starts_at' => '2025-03-01T09:00:00']));

        $this->assertSame($b['starts_at'], $a['starts_at']);
    }

    #[DataProvider('badDates')]
    public function testBadDatesAreRejected(string $value): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row(['starts_at' => $value]));

        $this->assertNull($row);
        $this->assertSame('bad_date', $reason);
    }

    /** @return array<string, array{string}> */
    public static function badDates(): array
    {
        return [
            'not a date' => ['not-a-date'],
            'impossible day' => ['2025-02-30T10:00:00'],
            'month 13' => ['2025-13-01T10:00:00'],
            'date only' => ['2025-03-01'],
            'has Z offset' => ['2025-03-01T09:00:00Z'],
            'has numeric offset' => ['2025-03-01T09:00:00+13:00'],
            'skipped by DST jump' => ['2025-09-28T02:30:00'],
        ];
    }

    public function testAmbiguousAutumnTimeIsAccepted(): void
    {
        // 2025-04-06 02:30 happens twice in Auckland. We accept it; PHP picks one of the
        // two real instants. Documented in DECISIONS.md.
        [$row, $reason] = $this->parser->parse(CsvFixture::row(['starts_at' => '2025-04-06T02:30:00']));

        $this->assertSame('ok', $reason);
        $this->assertContains($this->utc($row['starts_at']), ['2025-04-05 13:30:00', '2025-04-05 14:30:00']);
    }

    public function testEndsBeforeStartIsRejected(): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row([
            'starts_at' => '2025-06-30T17:00:00',
            'ends_at' => '2025-03-01T09:00:00',
        ]));

        $this->assertNull($row);
        $this->assertSame('ends_before_start', $reason);
    }

    public function testEndEqualToStartIsAllowed(): void
    {
        [, $reason] = $this->parser->parse(CsvFixture::row([
            'starts_at' => '2025-03-01T09:00:00',
            'ends_at' => '2025-03-01T09:00:00',
        ]));

        $this->assertSame('ok', $reason);
    }

    #[DataProvider('columns')]
    public function testEveryRequiredFieldIsChecked(string $column): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row([$column => '']));

        $this->assertNull($row);
        $this->assertSame('missing_field', $reason);
    }

    /** @return array<string, array{string}> */
    public static function columns(): array
    {
        $out = [];
        foreach (CsvReader::COLUMNS as $c) {
            $out[$c] = [$c];
        }
        return $out;
    }

    public function testUnknownRoleIsRejected(): void
    {
        [$row, $reason] = $this->parser->parse(CsvFixture::row(['role' => 'principal']));

        $this->assertNull($row);
        $this->assertSame('missing_field', $reason);
    }

    public function testRoleAndStatusAreCaseInsensitive(): void
    {
        [$row] = $this->parser->parse(CsvFixture::row(['role' => 'Teacher', 'status' => 'SUSPENDED']));

        $this->assertSame('teacher', $row['role']);
        $this->assertSame('suspended', $row['status']);
    }

    public function testRowWithWrongColumnCountIsRejected(): void
    {
        [$row, $reason] = $this->parser->parse(null);

        $this->assertNull($row);
        $this->assertSame('missing_field', $reason);
    }

    private function utc(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }
}
