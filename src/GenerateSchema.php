<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

use PDO;
use PDOException;
use RuntimeException;

final class GenerateSchema
{
    /**
     * Connect to PostgreSQL from DB_* environment variables and create
     * the enrolments table if it does not exist yet.
     *
     * Safe to run more than once: CREATE TABLE IF NOT EXISTS.
     *
     * @throws PDOException
     * @throws RuntimeException if the schema file cannot be read
     */
    public function run(): void
    {
        $sql = $this->schemaSql();

        $pdo = $this->connect();
        $pdo->exec($sql);
    }

    /** @throws RuntimeException */
    private function schemaSql(): string
    {
        $path = __DIR__ . '/schema.sql';
        $sql = is_readable($path) ? file_get_contents($path) : false;

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Could not read schema file: {$path}");
        }

        return $sql;
    }

    /** @throws PDOException */
    private function connect(): PDO
    {
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new PDOException('PDO pgsql driver not available. Enable the pdo_pgsql extension.');
        }

        $dsn = 'pgsql:host=' . $this->env('DB_HOST', 'localhost')
            . ';port=' . $this->env('DB_PORT', '5432')
            . ';dbname=' . $this->env('DB_NAME', 'sync');

        return new PDO(
            $dsn,
            $this->env('DB_USER', 'sync'),
            $this->env('DB_PASSWORD', 'sync'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
