<?php

declare(strict_types=1);

namespace Sync\Db;

use PDO;

final class Connection
{
    public static function fromEnv(): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST') ?: 'localhost',
            getenv('DB_PORT') ?: '5432',
            getenv('DB_NAME') ?: 'sync'
        );

        return new PDO(
            $dsn,
            getenv('DB_USER') ?: 'sync',
            getenv('DB_PASSWORD') ?: 'sync',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }
}