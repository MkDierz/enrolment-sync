<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Core\Persistence;

use PDO;
use RuntimeException;

/**
 * Session-level PostgreSQL advisory lock used to refuse a second
 * concurrent import. The lock is held by the PDO connection given
 * here - the same connection the import writes through - and is
 * released when release() is called or the connection closes.
 */
final class ImportLock
{
    private const int LOCK_KEY = 918273645;

    private bool $held = false;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /** @throws RuntimeException when another import already holds the lock */
    public function acquire(): void
    {
        if ($this->held) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT pg_try_advisory_lock(:key)');
        $stmt->execute([':key' => self::LOCK_KEY]);

        if ($stmt->fetchColumn() !== true) {
            throw new RuntimeException('Another import is already running');
        }

        $this->held = true;
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT pg_advisory_unlock(:key)');
        $stmt->execute([':key' => self::LOCK_KEY]);

        $this->held = false;
    }
}
