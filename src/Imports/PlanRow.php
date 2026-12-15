<?php

declare(strict_types=1);

namespace Sync\Import;

final class PlanRow
{
    /**
     * @param array<string,mixed>|null $row
     * @param list<string> $raw
     */
    public function __construct(
        public readonly int $line,
        public readonly string $action,
        public readonly string $reason,
        public readonly ?array $row = null,
        public readonly array $raw = [],
    ) {
    }
}