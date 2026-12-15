<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync;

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
        $sql = $this->getSchemaSql();

        $database = new Database();
        $pdo = $database->connect();

        try {
            $pdo->exec($sql);
        } finally {
            $database->disconnect();
        }
    }

    /** @throws RuntimeException */
    private function getSchemaSql(): string
    {
        $path = __DIR__ . '/schema.sql';
        $sql = is_readable($path) ? file_get_contents($path) : false;

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException("Could not read schema file: {$path}");
        }

        return $sql;
    }
}
