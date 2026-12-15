<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for the CLI import dry run (Step 0 of the
 * refactor plan). They pin the current JSON output for the sample
 * files against an empty test database, through the real CLI, so
 * later refactor steps can prove behaviour did not change.
 *
 * Test database settings come from the DB_* environment variables
 * (same names and defaults as src/Database.php). The database name
 * is the DB_NAME value with a "_test" suffix added unless it already
 * ends in "_test", and it is created if missing - so the tests never
 * truncate the development database.
 */
final class ImportCharacterizationTest extends TestCase
{
    private static ?PDO $testPdo = null;
    private static string $testDbName = '';

    /** @var array{host: string, port: string, user: string, password: string} */
    private static array $settings = [];

    public static function setUpBeforeClass(): void
    {
        self::$settings = [
            'host' => self::envValue('DB_HOST', 'localhost'),
            'port' => self::envValue('DB_PORT', '5432'),
            'user' => self::envValue('DB_USER', 'sync'),
            'password' => self::envValue('DB_PASSWORD', 'sync'),
        ];

        $dbName = self::envValue('DB_NAME', 'sync');
        self::$testDbName = str_ends_with($dbName, '_test') ? $dbName : $dbName . '_test';

        if (preg_match('/^[A-Za-z0-9_]+$/', self::$testDbName) !== 1) {
            self::fail("Refusing to use test database name: {$dbName}");
        }

        $admin = new PDO(
            self::dsn('postgres'),
            self::$settings['user'],
            self::$settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $stmt = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $stmt->execute([':name' => self::$testDbName]);

        if ($stmt->fetchColumn() === false) {
            $admin->exec('CREATE DATABASE "' . self::$testDbName . '"');
        }

        self::$testPdo = new PDO(
            self::dsn(self::$testDbName),
            self::$settings['user'],
            self::$settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $schema = file_get_contents(self::root() . '/src/schema.sql');
        self::assertNotFalse($schema, 'src/schema.sql could not be read');
        self::$testPdo->exec($schema);
    }

    public static function tearDownAfterClass(): void
    {
        self::$testPdo?->exec('TRUNCATE TABLE enrolments');
        self::$testPdo = null;
    }

    protected function setUp(): void
    {
        self::$testPdo?->exec('TRUNCATE TABLE enrolments');
    }

    public function testEnrolmentsSampleDryRunMatchesFixture(): void
    {
        $this->assertDryRunMatchesFixture(
            self::root() . '/sample/enrolments_sample.csv',
            self::root() . '/tests/fixtures/enrolments_sample.expected.json',
        );
    }

    public function testSmallDryRunMatchesFixture(): void
    {
        $this->assertDryRunMatchesFixture(
            self::root() . '/sample/small.csv',
            self::root() . '/tests/fixtures/small.expected.json',
        );
    }

    public function testReasonsDryRunMatchesFixture(): void
    {
        $this->assertDryRunMatchesFixture(
            self::root() . '/tests/fixtures/reasons.csv',
            self::root() . '/tests/fixtures/reasons.expected.json',
        );
    }

    public function testImpossibleDateRowIsSkippedAsBadDate(): void
    {
        $this->assertDryRunMatchesFixture(
            self::root() . '/tests/fixtures/impossible_date.csv',
            self::root() . '/tests/fixtures/impossible_date.expected.json',
        );
    }

    /** The fixtures together must exercise every reason code from the brief. */
    public function testFixturesCoverEveryReasonCode(): void
    {
        $allReasons = [
            'ok',
            'invalid_email',
            'missing_field',
            'bad_date',
            'ends_before_start',
            'role_conflict_in_file',
            'stale_source',
            'duplicate_in_file',
        ];

        $seen = [];

        foreach (
            [
                'enrolments_sample.expected.json',
                'small.expected.json',
                'reasons.expected.json',
            ] as $fixture
        ) {
            $decoded = json_decode(
                (string) file_get_contents(self::root() . '/tests/fixtures/' . $fixture),
                true,
            );
            self::assertIsArray($decoded, "{$fixture} is not valid JSON");

            foreach ($decoded['rows'] as $row) {
                $seen[$row['reason']] = true;
            }
        }

        foreach ($allReasons as $reason) {
            self::assertArrayHasKey($reason, $seen, "No fixture row has reason {$reason}");
        }
    }

    private function assertDryRunMatchesFixture(string $csvPath, string $fixturePath): void
    {
        [$exitCode, $stdout, $stderr] = $this->runImportDryRunJson($csvPath);

        self::assertSame(0, $exitCode, "CLI failed: {$stderr}");
        self::assertSame('', $stderr);

        $expected = file_get_contents($fixturePath);
        self::assertNotFalse($expected, "Fixture could not be read: {$fixturePath}");

        self::assertSame(rtrim($expected, "\r\n"), rtrim($stdout, "\r\n"));

        $decoded = json_decode($stdout, true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('rows', $decoded);
        self::assertIsArray($decoded['rows']);

        foreach ($decoded['rows'] as $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
        }

        $count = (int) self::$testPdo?->query('SELECT count(*) FROM enrolments')->fetchColumn();
        self::assertSame(0, $count, 'Dry run must not modify the database');
    }

    /**
     * Run bin/sync import --dry-run --format=json in a subprocess
     * against the test database and return [exit code, stdout, stderr].
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function runImportDryRunJson(string $csvPath): array
    {
        $env = getenv();
        self::assertIsArray($env);
        $env['DB_HOST'] = self::$settings['host'];
        $env['DB_PORT'] = self::$settings['port'];
        $env['DB_USER'] = self::$settings['user'];
        $env['DB_PASSWORD'] = self::$settings['password'];
        $env['DB_NAME'] = self::$testDbName;

        $process = proc_open(
            [
                PHP_BINARY,
                self::root() . '/bin/sync',
                'import',
                '--file',
                $csvPath,
                '--dry-run',
                '--format=json',
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            self::root(),
            $env,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';

        while (!feof($pipes[1]) || !feof($pipes[2])) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }

            foreach ($read as $pipe) {
                $chunk = fread($pipe, 8192);

                if ($chunk === false) {
                    continue;
                }

                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [$exitCode, $stdout, $stderr];
    }

    private static function dsn(string $database): string
    {
        return 'pgsql:host=' . self::$settings['host']
            . ';port=' . self::$settings['port']
            . ';dbname=' . $database;
    }

    private static function envValue(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }

    private static function root(): string
    {
        return dirname(__DIR__);
    }
}
