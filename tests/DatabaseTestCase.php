<?php

declare(strict_types=1);

namespace Sync\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Sync\Db\Connection;
use Sync\Db\Schema;
use Sync\Import\Importer;

/**
 * Base class for tests that need PostgreSQL. They run against a separate
 * "sync_test" database so your real data is never touched.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    private string|false $previousDbName = false;

    protected function setUp(): void
    {
        $this->previousDbName = getenv('DB_NAME');

        try {
            $admin = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=postgres',
                    getenv('DB_HOST') ?: 'localhost',
                    getenv('DB_PORT') ?: '5432'
                ),
                getenv('DB_USER') ?: 'sync',
                getenv('DB_PASSWORD') ?: 'sync',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $exists = $admin->query("SELECT 1 FROM pg_database WHERE datname = 'sync_test'")->fetchColumn();
            if (!$exists) {
                $admin->exec('CREATE DATABASE sync_test');
            }
        } catch (PDOException $e) {
            $this->markTestSkipped('PostgreSQL is not reachable: ' . $e->getMessage());
        }

        putenv('DB_NAME=sync_test'); // also inherited by CLI sub-processes the tests start
        $this->pdo = Connection::fromEnv();
        $this->pdo->exec('DROP TABLE IF EXISTS enrolments');
        Schema::create($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->previousDbName === false
            ? putenv('DB_NAME')
            : putenv('DB_NAME=' . $this->previousDbName);
        CsvFixture::cleanup();
    }

    /** @return list<array{line:int, action:string, reason:string}> */
    protected function runImport(string $path, bool $apply = true): array
    {
        $out = [];
        foreach ((new Importer($this->pdo))->run($path, $apply) as $r) {
            $out[] = ['line' => $r['line'], 'action' => $r['action'], 'reason' => $r['reason']];
        }
        return $out;
    }

    protected function countRows(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }
}
