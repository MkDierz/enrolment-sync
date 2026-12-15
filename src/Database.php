<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

use PDO;
use PDOException;

/**
 * Reusable PostgreSQL connection. Settings come from DB_* environment
 * variables (DB_HOST, DB_PORT, DB_USER, DB_PASSWORD, DB_NAME), so the
 * CLI, API and web UI can all share this one connection setup.
 *
 * Lifecycle: connect() once, reuse the returned PDO for every query,
 * then disconnect() when done. Calling connect() again while already
 * connected returns the same PDO instead of opening a new connection.
 */
final class Database
{
    private ?PDO $pdo = null;

    /** @throws PDOException */
    public function connect(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new PDOException('PDO pgsql driver not available. Enable the pdo_pgsql extension.');
        }

        $dsn = 'pgsql:host=' . $this->env('DB_HOST', 'localhost')
            . ';port=' . $this->env('DB_PORT', '5432')
            . ';dbname=' . $this->env('DB_NAME', 'sync');

        $this->pdo = new PDO(
            $dsn,
            $this->env('DB_USER', 'sync'),
            $this->env('DB_PASSWORD', 'sync'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        return $this->pdo;
    }

    /**
     * Close the connection. PDO has no close() method - dropping our
     * reference to the PDO object is what closes the connection.
     * Safe to call when not connected.
     */
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
