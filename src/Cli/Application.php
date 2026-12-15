<?php

declare(strict_types=1);

namespace Sync\Cli;

use Sync\Db\Connection;
use Sync\Db\Schema;
use Sync\Import\ImportException;
use Sync\Import\Importer;
use Throwable;

final class Application
{
    private const USAGE = "Usage:\n  php bin/sync import --file <csv> [--dry-run] [--format=json|text]\n  php bin/sync create-schema\n";

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;
        $args = array_slice($argv, 2);

        try {
            switch ($command) {
                case 'create-schema':
                    if ($args !== []) {
                        fwrite(STDERR, "create-schema does not accept arguments\n" . self::USAGE);
                        return 2;
                    }
                    Schema::create(Connection::fromEnv());
                    fwrite(STDOUT, "Schema ready.\n");
                    return 0;
                case 'import':
                    return $this->import($args);
                default:
                    fwrite(STDERR, self::USAGE);
                    return 2;
            }
        } catch (ImportException $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        } catch (Throwable $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /** @param list<string> $args */
    private function import(array $args): int
    {
        $file = null;
        $dry = false;
        $format = 'text';

        for ($i = 0; $i < count($args); $i++) {
            $a = $args[$i];
            if ($a === '--dry-run') {
                $dry = true;
            } elseif ($a === '--file') {
                $file = $args[++$i] ?? null;
            } elseif (str_starts_with($a, '--file=')) {
                $file = substr($a, 7);
            } elseif ($a === '--format') {
                $format = $args[++$i] ?? '';
            } elseif (str_starts_with($a, '--format=')) {
                $format = substr($a, 9);
            } else {
                fwrite(STDERR, "Unknown argument: $a\n" . self::USAGE);
                return 2;
            }
        }
        if ($file === null || $file === '') {
            fwrite(STDERR, "--file is required\n" . self::USAGE);
            return 2;
        }
        if (!in_array($format, ['json', 'text'], true)) {
            fwrite(STDERR, "--format must be json or text\n" . self::USAGE);
            return 2;
        }
        if (!is_file($file) || !is_readable($file)) {
            fwrite(STDERR, "Cannot read file: $file\n");
            return 1;
        }

        $importer = new Importer(Connection::fromEnv());
        $counts = [];
        $first = true;

        if ($format === 'json') {
            fwrite(STDOUT, '{"rows":[');
        }
        try {
            foreach ($importer->run($file, !$dry) as $r) {
                $counts[$r['action']] = ($counts[$r['action']] ?? 0) + 1;
                if ($format === 'json') {
                    $jsonRow = ['line' => $r['line'], 'action' => $r['action'], 'reason' => $r['reason']];
                    fwrite(STDOUT, ($first ? '' : ',') . json_encode($jsonRow, JSON_THROW_ON_ERROR));
                    $first = false;
                } else {
                    fwrite(STDOUT, sprintf("line %d: %s (%s)\n", $r['line'], $r['action'], $r['reason']));
                }
            }
        } catch (Throwable $e) {
            if ($format === 'json') {
                fwrite(STDOUT, "]}\n");
            }
            throw $e;
        }
        if ($format === 'json') {
            fwrite(STDOUT, "]}\n");
        } else {
            $parts = [];
            foreach ($counts as $action => $n) {
                $parts[] = "$action=$n";
            }
            fwrite(STDOUT, ($dry ? '[dry run] ' : '') . 'Summary: ' . implode(' ', $parts) . "\n");
        }
        return 0;
    }
}