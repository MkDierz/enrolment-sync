<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Performance;

use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs a generated 200,000-row import (every row a distinct
 * email+course, the worst case for the in-file index) through the
 * real CLI under memory_limit=128M and asserts the subprocess peak
 * usage, reported via an auto-prepended shutdown handler calling
 * memory_get_peak_usage(), stays below the limit.
 */
#[Group('performance')]
final class ImportMemoryTest extends TestCase
{
    private const ROWS = 200_000;
    private const LIMIT_BYTES = 128 * 1024 * 1024;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        TestDatabase::truncate();
    }

    protected function tearDown(): void
    {
        TestDatabase::truncate();

        foreach ($this->tempFiles as $file) {
            unlink($file);
        }
        $this->tempFiles = [];
    }

    public function testTwoHundredThousandRowsImportUnder128Mb(): void
    {
        $csv = $this->tempFile('enrolments-200k.csv');
        $this->writeRows($csv);

        $prepend = $this->tempFile('peak.php');
        file_put_contents(
            $prepend,
            '<?php register_shutdown_function(static function (): void {'
                . ' fwrite(STDERR, "PEAK_BYTES:" . memory_get_peak_usage(true) . "\n"); });',
        );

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

        $stdoutFile = $this->tempFile('stdout.txt');
        $stderrFile = $this->tempFile('stderr.txt');

        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            '-d',
            'auto_prepend_file=' . $prepend,
            dirname(__DIR__, 2) . '/bin/sync',
            'import',
            '--file',
            $csv,
            '--format=json',
        ])) . ' >' . escapeshellarg($stdoutFile) . ' 2>' . escapeshellarg($stderrFile);

        $exit = 0;
        exec($command, $unused, $exit);
        $stderr = (string) file_get_contents($stderrFile);

        self::assertSame(0, $exit, "Import failed: {$stderr}");
        self::assertMatchesRegularExpression('/PEAK_BYTES:(\d+)/', $stderr);

        preg_match('/PEAK_BYTES:(\d+)/', $stderr, $matches);
        self::assertLessThan(self::LIMIT_BYTES, (int) $matches[1], "Peak usage {$matches[1]} bytes");

        $stdout = (string) file_get_contents($stdoutFile);
        self::assertSame(self::ROWS, substr_count($stdout, '"action":"create"'));

        $count = (int) TestDatabase::pdo()
            ->query('SELECT count(*) FROM enrolments')->fetchColumn();
        self::assertSame(self::ROWS, $count);
    }

    private function writeRows(string $path): void
    {
        $roles = ['student', 'teacher', 'assistant'];
        $handle = fopen($path, 'w');
        self::assertNotFalse($handle);

        fwrite($handle, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");

        for ($i = 0; $i < self::ROWS; $i++) {
            fwrite($handle, sprintf(
                "user%06d@example.com,First%d,Last%d,COURSE-%03d,%s,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:%02d\n",
                $i,
                $i % 1000,
                $i % 1000,
                $i % 500,
                $roles[$i % 3],
                $i % 60,
            ));
        }

        fclose($handle);
    }

    private function tempFile(string $suffix): string
    {
        $path = sys_get_temp_dir() . '/import-memory-test-' . uniqid() . '-' . $suffix;
        $this->tempFiles[] = $path;

        return $path;
    }
}
