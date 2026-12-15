<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Core\Plan;

use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Plan\FileIndex;
use Dierz\EnrolmentSync\Core\Reason;
use PHPUnit\Framework\TestCase;

final class FileIndexTest extends TestCase
{
    private const EMAIL = 'user@example.com';
    private const COURSE = 'CS101';
    private const T1 = '2026-02-10T19:00:00Z';
    private const T2 = '2026-02-11T19:00:00Z';
    private const T3 = '2026-02-12T19:00:00Z';

    public function testFirstRowOfSingleRoleGroupReturnsNull(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T1));
    }

    public function testSameKeyAndTimestampAgainIsDuplicate(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T1));

        $second = $index->check(self::EMAIL, self::COURSE, self::T1);

        self::assertSame(Action::Skip, $second?->action);
        self::assertSame(Reason::DuplicateInFile, $second?->reason);
    }

    public function testOlderSecondRowIsStale(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T2));

        $second = $index->check(self::EMAIL, self::COURSE, self::T1);

        self::assertSame(Action::Skip, $second?->action);
        self::assertSame(Reason::StaleSource, $second?->reason);
    }

    public function testNewerSecondRowIsStillDuplicateFirstWins(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T1));

        $second = $index->check(self::EMAIL, self::COURSE, self::T3);

        self::assertSame(Action::Skip, $second?->action);
        self::assertSame(Reason::DuplicateInFile, $second?->reason);
    }

    public function testLaterRowsCompareAgainstTheFirstRow(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T2));
        // Older than the first row, even though newer than a skipped row would be.
        self::assertSame(
            Reason::StaleSource,
            $index->check(self::EMAIL, self::COURSE, self::T1)?->reason,
        );
        self::assertSame(
            Reason::DuplicateInFile,
            $index->check(self::EMAIL, self::COURSE, self::T3)?->reason,
        );
    }

    public function testTwoRolesConflictOnEveryRow(): void
    {
        $index = new FileIndex();
        $index->register(self::EMAIL, self::COURSE, 'student');
        $index->register(self::EMAIL, self::COURSE, 'teacher');

        $first = $index->check(self::EMAIL, self::COURSE, self::T1);
        $second = $index->check(self::EMAIL, self::COURSE, self::T1);

        self::assertSame(Action::Conflict, $first?->action);
        self::assertSame(Reason::RoleConflictInFile, $first?->reason);
        self::assertSame(Action::Conflict, $second?->action);
        self::assertSame(Reason::RoleConflictInFile, $second?->reason);
    }

    public function testDifferentCourseNeverCollides(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T1));
        self::assertNull($index->check(self::EMAIL, 'CS102', self::T1));
    }

    public function testDifferentEmailNeverCollides(): void
    {
        $index = $this->indexWith('student');

        self::assertNull($index->check(self::EMAIL, self::COURSE, self::T1));
        self::assertNull($index->check('other@example.com', self::COURSE, self::T1));
    }

    public function testPipeInCourseCodeDoesNotCollideWithSplitParts(): void
    {
        $index = new FileIndex();
        $index->register(self::EMAIL, 'CS|101', 'student');

        self::assertNull($index->check(self::EMAIL, 'CS|101', self::T1));
        self::assertSame(
            Reason::DuplicateInFile,
            $index->check(self::EMAIL, 'CS|101', self::T1)?->reason,
        );
        self::assertNull($index->check(self::EMAIL, 'CS', self::T1));
    }

    private function indexWith(string $role): FileIndex
    {
        $index = new FileIndex();
        $index->register(self::EMAIL, self::COURSE, $role);

        return $index;
    }
}
