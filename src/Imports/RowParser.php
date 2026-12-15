<?php

declare(strict_types=1);

namespace Sync\Import;

use DateTimeImmutable;
use DateTimeZone;

final class RowParser
{
    public const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];

    private DateTimeZone $tz;

    public function __construct()
    {
        $this->tz = new DateTimeZone('Pacific/Auckland');
    }

    /**
     * @param array<string,string>|null $raw
     * @return array{0: array<string,mixed>|null, 1: string} [normalised row or null, reason]
     */
    public function parse(?array $raw): array
    {
        if ($raw === null) {
            return [null, 'missing_field'];
        }
        foreach (CsvReader::COLUMNS as $c) {
            if ($raw[$c] === '') {
                return [null, 'missing_field'];
            }
        }

        $role = strtolower($raw['role']);
        $status = strtolower($raw['status']);
        if (!in_array($role, self::ROLES, true) || !in_array($status, self::STATUSES, true)) {
            return [null, 'missing_field']; // no dedicated code for bad role/status
        }

        $email = mb_strtolower($raw['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return [null, 'invalid_email'];
        }

        $starts = $this->date($raw['starts_at']);
        $ends = $this->date($raw['ends_at']);
        $updated = $this->date($raw['source_updated_at']);
        if ($starts === null || $ends === null || $updated === null) {
            return [null, 'bad_date'];
        }
        if ($ends < $starts) {
            return [null, 'ends_before_start'];
        }

        return [[
            'email' => $email,
            'first_name' => $this->name($raw['first_name']),
            'last_name' => $this->name($raw['last_name']),
            'course_code' => strtoupper($raw['course_code']),
            'role' => $role,
            'status' => $status,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'source_updated_at' => $updated,
        ], 'ok'];
    }

    /** Local Pacific/Auckland time -> UTC unix timestamp, or null if invalid. */
    private function date(string $v): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
            return null; // also rejects values with an offset or Z
        }
        $s = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $s, $this->tz);
        $err = DateTimeImmutable::getLastErrors();
        if ($d === false || ($err && ($err['warning_count'] > 0 || $err['error_count'] > 0))) {
            return null; // e.g. 2025-02-30
        }
        if ($d->format('Y-m-d H:i:s') !== $s) {
            return null; // time skipped by the DST jump
        }
        return $d->getTimestamp();
    }

    /** Collapses whitespace; fixes ALL CAPS / all lower; leaves mixed case (McDonald) alone. */
    private function name(string $v): string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        if ($v === mb_strtoupper($v) || $v === mb_strtolower($v)) {
            $v = mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
            $v = (string) preg_replace_callback(
                "/\\b(\\p{L})'(\\p{L})/u",
                static fn(array $m): string => $m[1] . "'" . mb_strtoupper($m[2]),
                $v
            );
        }
        return $v;
    }
}