<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Persistence;

use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use PDOException;
use PHPUnit\Framework\TestCase;

final class EnrolmentRepositoryTest extends TestCase
{
    private EnrolmentRepository $repository;

    protected function setUp(): void
    {
        TestDatabase::truncate();
        $this->repository = new EnrolmentRepository(TestDatabase::pdo());
    }

    public function testInsertThenFindReturnsTheRow(): void
    {
        $this->repository->insert($this->row());

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('First', $found['first_name']);
        self::assertSame('Last', $found['last_name']);
        self::assertSame('active', $found['status']);
        self::assertSame(
            strtotime('2026-03-10T20:00:00Z'),
            strtotime((string) $found['starts_at']),
        );
        self::assertSame(
            strtotime('2026-02-10T19:00:00Z'),
            strtotime((string) $found['source_updated_at']),
        );
    }

    public function testFindMissingRowReturnsNull(): void
    {
        self::assertNull($this->repository->find('nobody@example.com', 'CS101', 'student'));
    }

    public function testUpdateChangesTheStoredRow(): void
    {
        $this->repository->insert($this->row());
        $this->repository->update($this->row([
            'first_name' => 'Changed',
            'status' => 'suspended',
            'source_updated_at' => '2026-02-12T19:00:00Z',
        ]));

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('Changed', $found['first_name']);
        self::assertSame('suspended', $found['status']);
        self::assertSame(
            strtotime('2026-02-12T19:00:00Z'),
            strtotime((string) $found['source_updated_at']),
        );
    }

    public function testTwoIdenticalKeysCannotBeInserted(): void
    {
        $this->repository->insert($this->row());

        $this->expectException(PDOException::class);

        try {
            $this->repository->insert($this->row(['first_name' => 'Other']));
        } finally {
            $count = (int) TestDatabase::pdo()
                ->query('SELECT count(*) FROM enrolments')->fetchColumn();
            self::assertSame(1, $count);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'email' => 'user@example.com',
            'first_name' => 'First',
            'last_name' => 'Last',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-10T20:00:00Z',
            'ends_at' => '2026-11-10T04:00:00Z',
            'status' => 'active',
            'source_updated_at' => '2026-02-10T19:00:00Z',
        ], $overrides);
    }
}
