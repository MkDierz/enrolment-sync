<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core;

use Dierz\EnrolmentSync\Core\Csv\CsvReader;
use Dierz\EnrolmentSync\Core\ImportService;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Persistence\ImportLock;
use Dierz\EnrolmentSync\Core\Plan\RowClassifier;
use Dierz\EnrolmentSync\Core\Row\RowNormalizer;
use Dierz\EnrolmentSync\Core\Row\RowValidator;
use Dierz\EnrolmentSync\Core\RowOutcome;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportServiceTest extends TestCase
{
    private PDO $pdo;
    private EnrolmentRepository $repository;
    private ImportService $service;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        TestDatabase::truncate();
        $this->pdo = TestDatabase::pdo();
        $this->repository = new EnrolmentRepository($this->pdo);
        $this->service = $this->makeService($this->repository);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            unlink($file);
        }
        $this->tempFiles = [];
    }

    public function testPreviewDoesNotWriteButApplyDoes(): void
    {
        $this->repository->insert($this->storedAlice());
        $before = $this->snapshot();

        $file = $this->csvFile();

        $preview = $this->outcomes($this->service->preview($file));

        self::assertSame([
            [1, 'update', 'ok'],
            [2, 'create', 'ok'],
            [3, 'skip', 'invalid_email'],
        ], $preview);

        // The point of the refactor: preview must not change a byte.
        self::assertSame($before, $this->snapshot());

        $applied = $this->outcomes($this->service->apply($file));

        self::assertSame($preview, $applied);

        $alice = $this->repository->find('alice@example.com', 'CS101', 'student');
        $bob = $this->repository->find('bob@example.com', 'CS102', 'teacher');

        self::assertNotNull($alice);
        self::assertSame('Changed', $alice['first_name']);
        self::assertNotNull($bob);
        self::assertSame(2, $this->countRows());
    }

    public function testApplyIsIdempotent(): void
    {
        $this->repository->insert($this->storedAlice());
        $file = $this->csvFile();

        $this->outcomes($this->service->apply($file));
        $afterFirst = $this->snapshot();

        $second = $this->outcomes($this->service->apply($file));

        self::assertSame([
            [1, 'unchanged', 'ok'],
            [2, 'unchanged', 'ok'],
            [3, 'skip', 'invalid_email'],
        ], $second);
        self::assertSame($afterFirst, $this->snapshot());
    }

    public function testSecondApplyIsRefusedWhileLockIsHeld(): void
    {
        $settings = TestDatabase::settings();
        $otherPdo = new PDO(
            'pgsql:host=' . $settings['host'] . ';port=' . $settings['port']
                . ';dbname=' . $settings['database'],
            $settings['user'],
            $settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $otherLock = new ImportLock($otherPdo);
        $otherLock->acquire();

        $file = $this->csvFile();

        try {
            // Preview takes no write lock, so it still works.
            self::assertCount(3, $this->outcomes($this->service->preview($file)));

            try {
                $this->outcomes($this->service->apply($file));
                self::fail('Expected a RuntimeException');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Another import is already running', $e->getMessage());
            }

            // The refused apply wrote nothing and did no harm.
            self::assertSame(0, $this->countRows());
        } finally {
            $otherLock->release();
        }

        // Once released, the same apply succeeds.
        $this->outcomes($this->service->apply($file));
        self::assertSame(2, $this->countRows());
    }

    public function testFailedApplyRollsBackEveryWrite(): void
    {
        $file = $this->tempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'good1@example.com,First,Last,CS201,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'boom@example.com,First,Last,CS202,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            'good2@example.com,First,Last,CS203,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            '',
        ]));

        $this->pdo->exec(
            "CREATE OR REPLACE FUNCTION fail_on_boom_insert() RETURNS trigger AS \$\$
             BEGIN
                 IF NEW.email = 'boom@example.com' THEN
                     RAISE EXCEPTION 'boom insert';
                 END IF;
                 RETURN NEW;
             END;
             \$\$ LANGUAGE plpgsql",
        );
        $this->pdo->exec('DROP TRIGGER IF EXISTS fail_on_boom ON enrolments');
        $this->pdo->exec(
            'CREATE TRIGGER fail_on_boom BEFORE INSERT ON enrolments'
            . ' FOR EACH ROW EXECUTE FUNCTION fail_on_boom_insert()',
        );

        try {
            try {
                $this->outcomes($this->service->apply($file));
                self::fail('Expected a PDOException');
            } catch (PDOException $e) {
                self::assertStringContainsString('boom insert', $e->getMessage());
            }

            // The good row written before the failure was rolled back too.
            self::assertSame(0, $this->countRows());
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS fail_on_boom ON enrolments');
            $this->pdo->exec('DROP FUNCTION IF EXISTS fail_on_boom_insert()');
        }
    }

    private function makeService(EnrolmentRepository $repository): ImportService
    {
        return new ImportService(
            new CsvReader(),
            new RowNormalizer(),
            new RowValidator(),
            new RowClassifier(),
            $repository,
            new EnrolmentApplier($repository),
            $this->pdo,
            new ImportLock($this->pdo),
        );
    }

    /** @param iterable<RowOutcome> $outcomes @return list<array{0: int, 1: string, 2: string}> */
    private function outcomes(iterable $outcomes): array
    {
        $result = [];

        foreach ($outcomes as $outcome) {
            $result[] = [$outcome->line, $outcome->action->value, $outcome->reason->value];
        }

        return $result;
    }

    private function snapshot(): string
    {
        $rows = $this->pdo->query(
            'SELECT email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at
             FROM enrolments ORDER BY email, course_code, role',
        )->fetchAll(PDO::FETCH_ASSOC);

        return (string) json_encode($rows);
    }

    private function countRows(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }

    /** @return array<string, string> */
    private function storedAlice(): array
    {
        return [
            'email' => 'alice@example.com',
            'first_name' => 'Alice',
            'last_name' => 'Original',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-10T20:00:00Z',
            'ends_at' => '2026-11-10T04:00:00Z',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T19:00:00Z',
        ];
    }

    private function csvFile(): string
    {
        return $this->tempCsv(implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            // Update of the seeded row: newer source_updated_at, changed name.
            'alice@example.com,Changed,Original,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-12T08:00:00',
            // Create.
            'bob@example.com,Bob,New,CS102,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            // Invalid email.
            'not-an-email,First,Last,CS103,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
            '',
        ]));
    }

    private function tempCsv(string $content): string
    {
        $path = sys_get_temp_dir() . '/import-service-test-' . uniqid() . '.csv';
        $this->tempFiles[] = $path;
        file_put_contents($path, $content);

        return $path;
    }
}
