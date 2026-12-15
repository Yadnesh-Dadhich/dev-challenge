<?php

declare(strict_types=1);

namespace Sync\Import;

use Generator;

final class Planner
{
    private RowParser $parser;

    public function __construct()
    {
        $this->parser = new RowParser();
    }

    /** @return Generator<int, PlanRow> */
    public function plan(string $path): Generator
    {
        // Pass 1: which roles exist per (email, course), and the first timestamp per (email, course, role).
        $roles = [];
        $first = [];
        foreach ((new CsvReader($path))->rows() as $record) {
            [$row] = $this->parser->parse($record['values']);
            if ($row === null) {
                continue;
            }
            $ec = self::key($row['email'], $row['course_code']);
            $roles[$ec] = ($roles[$ec] ?? 0) | self::roleBit($row['role']);
            $ecr = self::key($row['email'], $row['course_code'], $row['role']);
            $first[$ecr] ??= $row['source_updated_at'];
        }

        // Pass 2: classify each row in file order.
        $done = [];
        foreach ((new CsvReader($path))->rows() as $line => $record) {
            [$row, $reason] = $this->parser->parse($record['values']);
            if ($row === null) {
                yield new PlanRow($line, 'skip', $reason, null, $record['raw']);
                continue;
            }
            $ec = self::key($row['email'], $row['course_code']);
            $mask = $roles[$ec];
            if (($mask & ($mask - 1)) !== 0) {
                yield new PlanRow($line, 'conflict', 'role_conflict_in_file', $row, $record['raw']);
                continue;
            }
            $ecr = self::key($row['email'], $row['course_code'], $row['role']);
            if (isset($done[$ecr])) {
                $stale = $row['source_updated_at'] < $first[$ecr];
                yield new PlanRow($line, 'skip', $stale ? 'stale_source' : 'duplicate_in_file', $row, $record['raw']);
                continue;
            }
            $done[$ecr] = true;
            yield new PlanRow($line, 'create', 'ok', $row, $record['raw']);
        }
    }

    private static function key(string ...$parts): string
    {
        return hash('xxh3', implode("\0", $parts), true);
    }

    private static function roleBit(string $role): int
    {
        return 1 << (int) array_search($role, RowParser::ROLES, true);
    }
}