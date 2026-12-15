<?php

declare(strict_types=1);

namespace Sync\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Argument handling. These all fail before touching the database. */
final class CliTest extends TestCase
{
    /** @param list<string> $args @return array{int, string} exit code and stderr */
    private function cli(array $args): array
    {
        $proc = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/sync', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $err];
    }

    /** @param list<string> $args */
    #[DataProvider('badInvocations')]
    public function testInvalidArgumentsExitWithCode2AndUsage(array $args): void
    {
        [$code, $err] = $this->cli($args);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Usage', $err);
        $this->assertStringNotContainsString('Stack trace', $err);
    }

    /** @return array<string, array{list<string>}> */
    public static function badInvocations(): array
    {
        return [
            'no command' => [[]],
            'unknown command' => [['frobnicate']],
            'import without --file' => [['import']],
            'unknown flag' => [['import', '--file', 'x.csv', '--nope']],
            'bad format' => [['import', '--file', 'x.csv', '--format=xml']],
        ];
    }
}
