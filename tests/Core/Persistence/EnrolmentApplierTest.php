<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Persistence;

use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Classification;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentApplier;
use Dierz\EnrolmentSync\Core\Persistence\EnrolmentRepository;
use Dierz\EnrolmentSync\Core\Reason;
use Dierz\EnrolmentSync\Tests\Support\TestDatabase;
use RuntimeException;
use PHPUnit\Framework\TestCase;

final class EnrolmentApplierTest extends TestCase
{
    private EnrolmentRepository $repository;
    private EnrolmentApplier $applier;

    protected function setUp(): void
    {
        TestDatabase::truncate();
        $this->repository = new EnrolmentRepository(TestDatabase::pdo());
        $this->applier = new EnrolmentApplier($this->repository);
    }

    public function testApplyCreateInsertsTheRow(): void
    {
        $this->applier->apply(new Classification(Action::Create, Reason::Ok, $this->row()));

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('First', $found['first_name']);
    }

    public function testApplyUpdateUpdatesTheRow(): void
    {
        $this->repository->insert($this->row());

        $this->applier->apply(new Classification(
            Action::Update,
            Reason::Ok,
            $this->row([
                'first_name' => 'Changed',
                'source_updated_at' => '2026-02-12T19:00:00Z',
            ]),
        ));

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('Changed', $found['first_name']);
    }

    public function testApplyNoOpActionsWriteNothing(): void
    {
        $this->repository->insert($this->row());

        foreach ([Action::Unchanged, Action::Skip, Action::Conflict] as $action) {
            $this->applier->apply(new Classification($action, Reason::Ok));
        }

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('First', $found['first_name']);
        self::assertNull($this->repository->find('other@example.com', 'CS101', 'student'));
    }

    public function testApplyUpdateAgainstNewerStoredRowDoesNotOverwrite(): void
    {
        // Stored row is newer than the row being applied, as if it
        // changed after classification.
        $this->repository->insert($this->row([
            'first_name' => 'Newer',
            'source_updated_at' => '2026-02-12T19:00:00Z',
        ]));

        try {
            $this->applier->apply(new Classification(Action::Update, Reason::Ok, $this->row([
                'first_name' => 'Older',
                'source_updated_at' => '2026-02-11T19:00:00Z',
            ])));
            self::fail('Expected a RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Refusing to overwrite', $e->getMessage());
        }

        $found = $this->repository->find('user@example.com', 'CS101', 'student');

        self::assertNotNull($found);
        self::assertSame('Newer', $found['first_name']);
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
