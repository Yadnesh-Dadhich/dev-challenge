<?php

declare(strict_types=1);

namespace Sync\Db;

use PDO;

final class EnrolmentRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function tableExists(): bool
    {
        return (bool) $this->pdo->query("SELECT to_regclass('public.enrolments')")->fetchColumn();
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string, array<string,mixed>> keyed "email\0course_code"
     */
    public function find(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT e.email, e.course_code, e.first_name, e.last_name, e.role, e.status,
                    extract(epoch FROM e.starts_at)::bigint AS starts_at,
                    extract(epoch FROM e.ends_at)::bigint AS ends_at,
                    extract(epoch FROM e.source_updated_at)::bigint AS source_updated_at
             FROM enrolments e
             JOIN unnest(?::text[], ?::text[]) AS k(email, course_code)
               ON e.email = k.email AND e.course_code = k.course_code'
        );
        $stmt->execute([
            self::pgArray(array_column($rows, 'email')),
            self::pgArray(array_column($rows, 'course_code')),
        ]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            foreach (['starts_at', 'ends_at', 'source_updated_at'] as $f) {
                $r[$f] = (int) $r[$f];
            }
            $out[$r['email'] . "\0" . $r['course_code']] = $r;
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $rows unique by (email, course_code) */
    public function upsert(array $rows): void
    {
        $values = [];
        $params = [];
        foreach ($rows as $r) {
            $values[] = '(?,?,?,?,?,to_timestamp(CAST(? AS bigint)),to_timestamp(CAST(? AS bigint)),?,to_timestamp(CAST(? AS bigint)))';
            array_push(
                $params,
                $r['email'], $r['first_name'], $r['last_name'], $r['course_code'], $r['role'],
                $r['starts_at'], $r['ends_at'], $r['status'], $r['source_updated_at']
            );
        }
        $sql = 'INSERT INTO enrolments
                  (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
                VALUES ' . implode(',', $values) . '
                ON CONFLICT (email, course_code) DO UPDATE SET
                  first_name = EXCLUDED.first_name,
                  last_name = EXCLUDED.last_name,
                  role = EXCLUDED.role,
                  starts_at = EXCLUDED.starts_at,
                  ends_at = EXCLUDED.ends_at,
                  status = EXCLUDED.status,
                  source_updated_at = EXCLUDED.source_updated_at
                WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at';
        $this->pdo->prepare($sql)->execute($params);
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        return '{' . implode(',', array_map(
            static fn(string $s): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"',
            $values
        )) . '}';
    }
}