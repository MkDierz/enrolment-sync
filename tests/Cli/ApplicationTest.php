<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Cli;

use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    protected function setUp(): void
    {
        TestDatabase::truncate();
    }

    public function testNoArgumentsIsUsageError(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli([]);

        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Usage:', $stderr);
    }

    public function testUnknownCommandIsUsageError(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli(['frobnicate']);

        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Unknown command: frobnicate', $stderr);
    }

    public function testImportWithoutFileIsUsageError(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli(['import']);

        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('--file is required', $stderr);
    }

    public function testImportWithUnknownFormatIsUsageError(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli([
            'import', '--file', 'x.csv', '--format', 'yaml',
        ]);

        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Error:', $stderr);
    }

    public function testImportMissingFileIsRuntimeErrorWithEmptyStdout(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli([
            'import', '--file', '/no/such/file.csv', '--dry-run', '--format=json',
        ]);

        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Error: File not found: /no/such/file.csv', $stderr);
    }

    public function testHelpExitsZero(): void
    {
        [$exit, $stdout] = $this->runCli(['--help']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Usage:', $stdout);
    }

    public function testCreateSchemaExitsZero(): void
    {
        [$exit, $stdout] = $this->runCli(['create-schema']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Schema created.', $stdout);
    }

    public function testImportTextFormatEndsWithSummary(): void
    {
        [$exit, $stdout, $stderr] = $this->runCli([
            'import',
            '--file',
            dirname(__DIR__, 2) . '/tests/fixtures/reasons.csv',
            '--dry-run',
        ]);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString("Line 1: create (ok)\n", $stdout);
        self::assertStringContainsString(
            "Summary: create: 1, update: 0, unchanged: 0, skip: 8, conflict: 2\n",
            $stdout,
        );
    }

    /**
     * Run bin/sync in a subprocess against the test database.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runCli(array $args): array
    {
        $settings = TestDatabase::settings();

        foreach ([
            'DB_HOST' => $settings['host'],
            'DB_PORT' => $settings['port'],
            'DB_USER' => $settings['user'],
            'DB_PASSWORD' => $settings['password'],
            'DB_NAME' => $settings['database'],
        ] as $name => $value) {
            putenv("{$name}={$value}");
        }

        $stderrFile = tempnam(sys_get_temp_dir(), 'cli-stderr-');
        $command = implode(' ', array_map(
            'escapeshellarg',
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync', ...$args],
        )) . ' 2>' . escapeshellarg($stderrFile);

        $lines = [];
        $exit = 0;
        exec($command, $lines, $exit);

        $stdout = implode("\n", $lines) . ($lines === [] ? '' : "\n");
        $stderr = (string) file_get_contents($stderrFile);
        unlink($stderrFile);

        return [$exit, $stdout, $stderr];
    }
}
