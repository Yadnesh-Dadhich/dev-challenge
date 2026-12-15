<?php

declare(strict_types=1);

namespace Sync\Import;

use Generator;
use PDO;
use Sync\Db\EnrolmentRepository;

final class Importer
{
    private const CHUNK = 1000;
    private const LOCK_KEY = 727001;

    private Planner $planner;

    public function __construct(private PDO $pdo)
    {
        $this->planner = new Planner();
    }

    /**
     * Streams one result per data row. With $apply = false nothing is written.
     * @return Generator<int, array{line:int, action:string, reason:string, raw:list<string>}>
     */
    public function run(string $path, bool $apply): Generator
    {
        $repo = new EnrolmentRepository($this->pdo);
        $exists = $repo->tableExists();
        if ($apply && !$exists) {
            throw new SchemaMissingException('Table "enrolments" is missing. Run: php bin/sync create-schema');
        }

        if ($apply) {
            $this->pdo->beginTransaction();
            // Concurrent imports queue here; the second one then sees the first one's data.
            $this->pdo->query('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
        }

        try {
            $chunk = [];
            foreach ($this->planner->plan($path) as $p) {
                $chunk[] = $p;
                if (count($chunk) >= self::CHUNK) {
                    yield from $this->resolve($chunk, $repo, $exists, $apply);
                    $chunk = [];
                }
            }
            if ($chunk) {
                yield from $this->resolve($chunk, $repo, $exists, $apply);
            }
            if ($apply) {
                $this->pdo->commit();
            }
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    /**
     * @param list<PlanRow> $chunk
     * @return Generator<int, array{line:int, action:string, reason:string, raw:list<string>}>
     */
    private function resolve(array $chunk, EnrolmentRepository $repo, bool $exists, bool $apply): Generator
    {
        $candidates = [];
        foreach ($chunk as $p) {
            if ($p->action === 'create') {
                $candidates[] = $p->row;
            }
        }
        $existing = $exists ? $repo->find($candidates) : [];

        $writes = [];
        $out = [];
        foreach ($chunk as $p) {
            $action = $p->action;
            $reason = $p->reason;
            if ($action === 'create') {
                $row = $p->row;
                $stored = $existing[$row['email'] . "\0" . $row['course_code']] ?? null;
                if ($stored === null) {
                    $writes[] = $row;
                } elseif ($row['source_updated_at'] < $stored['source_updated_at']) {
                    $action = 'skip';
                    $reason = 'stale_source';
                } elseif ($this->same($row, $stored)) {
                    $action = 'unchanged';
                } else {
                    $action = 'update';
                    $writes[] = $row;
                }
            }
            $out[] = [
                'line' => $p->line,
                'action' => $action,
                'reason' => $reason,
                'raw' => $p->raw,
            ];
        }

        if ($apply && $writes) {
            $repo->upsert($writes);
        }
        yield from $out;
    }

    /**
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private function same(array $a, array $b): bool
    {
        foreach (['first_name', 'last_name', 'role', 'status', 'starts_at', 'ends_at', 'source_updated_at'] as $f) {
            if ($a[$f] !== $b[$f]) {
                return false;
            }
        }
        return true;
    }
}