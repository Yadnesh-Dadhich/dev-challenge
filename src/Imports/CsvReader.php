<?php

declare(strict_types=1);

namespace Sync\Import;

use Generator;

final class CsvReader
{
    public const COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    /** @var resource */
    private $handle;
    private string $delimiter;
    /** @var array<string,int> */
    private array $map = [];
    private int $width;

    public function __construct(string $path)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportException("Cannot read file: $path");
        }
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new ImportException("Cannot open file: $path");
        }
        $this->handle = $h;

        $first = fgets($h);
        if ($first === false || trim($first) === '') {
            throw new ImportException('File is empty or has no header row.');
        }
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);

        $best = ',';
        $bestCount = -1;
        foreach ([',', ';', "\t"] as $d) {
            $c = substr_count($first, $d);
            if ($c > $bestCount) {
                $best = $d;
                $bestCount = $c;
            }
        }
        $this->delimiter = $best;

        $header = str_getcsv(rtrim($first, "\r\n"), $this->delimiter, '"', '');
        foreach ($header as $i => $name) {
            $this->map[strtolower(trim((string) $name))] = $i;
        }
        $missing = array_diff(self::COLUMNS, array_keys($this->map));
        if ($missing) {
            throw new ImportException('Missing column(s): ' . implode(', ', $missing));
        }
        $this->width = count($header);
    }

    /**
     * @return Generator<int, array{values: array<string,string>|null, raw: list<string>}>
     */
    public function rows(): Generator
    {
        $line = 0;
        while (($cells = fgetcsv($this->handle, 0, $this->delimiter, '"', '')) !== false) {
            if ($cells === [null]) {
                continue; // blank line, not counted
            }
            $line++;
            $raw = array_map(fn($cell): string => $this->decode((string) $cell), $cells);
            if (count($cells) !== $this->width) {
                yield $line => ['values' => null, 'raw' => $raw];
                continue;
            }
            $out = [];
            foreach (self::COLUMNS as $name) {
                $out[$name] = trim($raw[$this->map[$name]]);
            }
            yield $line => ['values' => $out, 'raw' => $raw];
        }
    }

    private function decode(string $v): string
    {
        if (!mb_check_encoding($v, 'UTF-8')) {
            $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
        }
        return $v;
    }
}