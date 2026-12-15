<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Persistence;

use PDO;

/**
 * SQL-only access to the enrolments table. Makes no decisions:
 * callers pass normalized rows and read back stored rows.
 */
final class EnrolmentRepository
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * @return array<string, mixed>|null the stored row, or null when
     *         no enrolment exists for the key
     */
    public function find(string $email, string $courseCode, string $role): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT first_name, last_name, starts_at, ends_at, status, source_updated_at
             FROM enrolments
             WHERE email = :email
               AND course_code = :course_code
               AND "role" = :role
             LIMIT 1',
        );

        $stmt->execute([
            ':email' => $email,
            ':course_code' => $courseCode,
            ':role' => $role,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Batch version of find(). Keys are email+course+role triples;
     * the result is keyed by storedKey() for the rows that exist.
     *
     * @param list<array{email: string, course_code: string, role: string}> $keys
     * @return array<string, array<string, mixed>>
     */
    public function findMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $tuples = [];
        $params = [];

        foreach ($keys as $key) {
            $tuples[] = '(?,?,?)';
            $params[] = $key['email'];
            $params[] = $key['course_code'];
            $params[] = $key['role'];
        }

        $stmt = $this->pdo->prepare(
            'SELECT email, course_code, "role", first_name, last_name, starts_at, ends_at, status, source_updated_at
             FROM enrolments
             WHERE (email, course_code, "role") IN (' . implode(',', $tuples) . ')',
        );
        $stmt->execute($params);

        $found = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $found[self::storedKey($row['email'], $row['course_code'], $row['role'])] = $row;
        }

        return $found;
    }

    /**
     * Batch write: insert each row, or update the stored row on
     * conflict - but only when the stored source_updated_at is not
     * newer than the incoming one (EXCLUDED.source_updated_at).
     *
     * @param list<array<string, mixed>> $rows normalized enrolment rows
     */
    public function upsertMany(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $tuples = [];
        $params = [];

        foreach ($rows as $row) {
            $tuples[] = '(?,?,?,?,?,?,?,?,?)';
            $params[] = $row['email'];
            $params[] = $row['first_name'];
            $params[] = $row['last_name'];
            $params[] = $row['course_code'];
            $params[] = $row['role'];
            $params[] = $row['starts_at'];
            $params[] = $row['ends_at'];
            $params[] = $row['status'];
            $params[] = $row['source_updated_at'];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO enrolments (email, first_name, last_name, course_code, "role", starts_at, ends_at, status, source_updated_at)
             VALUES ' . implode(',', $tuples) . '
             ON CONFLICT (email, course_code, "role") DO UPDATE
             SET first_name = EXCLUDED.first_name,
                 last_name = EXCLUDED.last_name,
                 starts_at = EXCLUDED.starts_at,
                 ends_at = EXCLUDED.ends_at,
                 status = EXCLUDED.status,
                 source_updated_at = EXCLUDED.source_updated_at
             WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at',
        );
        $stmt->execute($params);
    }

    /** Map key joining an enrolment identity (NUL cannot appear in the parts). */
    public static function storedKey(string $email, string $courseCode, string $role): string
    {
        return $email . "\0" . $courseCode . "\0" . $role;
    }

    /** @param array<string, mixed> $row a normalized enrolment row */
    public function insert(array $row): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO enrolments (email, first_name, last_name, course_code, "role", starts_at, ends_at, status, source_updated_at)
             VALUES (:email, :first_name, :last_name, :course_code, :role, :starts_at, :ends_at, :status, :source_updated_at)',
        );

        $stmt->execute([
            ':email' => $row['email'],
            ':first_name' => $row['first_name'],
            ':last_name' => $row['last_name'],
            ':course_code' => $row['course_code'],
            ':role' => $row['role'],
            ':starts_at' => $row['starts_at'],
            ':ends_at' => $row['ends_at'],
            ':status' => $row['status'],
            ':source_updated_at' => $row['source_updated_at'],
        ]);
    }

    /**
     * Update one row, but only when the stored source_updated_at is
     * not newer than the incoming one. Returns the number of rows
     * affected (0 when the guard rejected the update).
     *
     * @param array<string, mixed> $row a normalized enrolment row
     */
    public function update(array $row): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE enrolments
             SET first_name = :first_name,
                 last_name = :last_name,
                 starts_at = :starts_at,
                 ends_at = :ends_at,
                 status = :status,
                 source_updated_at = :source_updated_at
             WHERE email = :email
               AND course_code = :course_code
               AND "role" = :role
               AND source_updated_at <= :guard_source_updated_at',
        );

        $stmt->execute([
            ':first_name' => $row['first_name'],
            ':last_name' => $row['last_name'],
            ':starts_at' => $row['starts_at'],
            ':ends_at' => $row['ends_at'],
            ':status' => $row['status'],
            ':source_updated_at' => $row['source_updated_at'],
            ':email' => $row['email'],
            ':course_code' => $row['course_code'],
            ':role' => $row['role'],
            ':guard_source_updated_at' => $row['source_updated_at'],
        ]);

        return $stmt->rowCount();
    }
}
