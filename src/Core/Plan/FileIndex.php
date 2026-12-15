<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Plan;

use DateTimeImmutable;
use Dierz\EnrolmentSync\Core\Action;
use Dierz\EnrolmentSync\Core\Classification;
use Dierz\EnrolmentSync\Core\Columns;
use Dierz\EnrolmentSync\Core\Reason;

/**
 * In-file state per email+course: role conflicts, duplicates and
 * stale duplicates. One flat map holds an int role bitmask per key
 * after pass 1; pass 2 rewrites a single-role key's entry to the
 * string "mask|source_updated_at" when its first row is seen, so a
 * string value means "already seen" and carries the first row's
 * timestamp. The flat map keeps memory down on 200k-row files.
 */
final class FileIndex
{
    /** @var array<string, int|string> */
    private array $personCourseInfo = [];

    /** Pass 1: record the role of a valid row. */
    public function register(string $email, string $courseCode, string $role): void
    {
        $key = $this->key($email, $courseCode);
        $info = $this->personCourseInfo[$key] ?? 0;

        if (is_string($info)) {
            [$mask, $firstSourceUpdatedAt] = explode('|', $info, 2);
            $mask = (int) $mask | (1 << Columns::ROLES[$role]);
            $this->personCourseInfo[$key] = $mask . '|' . $firstSourceUpdatedAt;
            return;
        }

        $this->personCourseInfo[$key] = $info | (1 << Columns::ROLES[$role]);
    }

    /**
     * Pass 2: classify a valid row against earlier rows in the file.
     * Returns conflict for multi-role groups and skip for repeats;
     * returns null for the first row of a single-role group and
     * records that row as seen.
     */
    public function check(string $email, string $courseCode, string $sourceUpdatedAt): ?Classification
    {
        $key = $this->key($email, $courseCode);
        $info = $this->personCourseInfo[$key] ?? 0;

        if (is_string($info)) {
            [$roleMask, $firstSourceUpdatedAt] = explode('|', $info, 2);
            $roleMask = (int) $roleMask;
        } else {
            $roleMask = $info;
            $firstSourceUpdatedAt = null;
        }

        // More than one distinct role <=> more than one bit set.
        if (($roleMask & ($roleMask - 1)) !== 0) {
            return new Classification(Action::Conflict, Reason::RoleConflictInFile);
        }

        if ($firstSourceUpdatedAt !== null) {
            $isStale = new DateTimeImmutable($sourceUpdatedAt)
                < new DateTimeImmutable($firstSourceUpdatedAt);

            return new Classification(
                Action::Skip,
                $isStale ? Reason::StaleSource : Reason::DuplicateInFile,
            );
        }

        $this->personCourseInfo[$key] = $roleMask . '|' . $sourceUpdatedAt;

        return null;
    }

    /**
     * Build the per email+course key. The separator is a NUL byte,
     * which cannot appear in a validated email address or in a
     * course code read from a CSV line, so parts can never collide
     * the way a printable separator in a course code could.
     */
    private function key(string $email, string $courseCode): string
    {
        return $email . "\0" . $courseCode;
    }
}
