<?php

declare(strict_types=1);

namespace Dierz\EnrolmentSync\Tests\Support;

use PDO;
use RuntimeException;

/**
 * Shared test-database access for integration tests. Settings come
 * from the DB_* environment variables (same names and defaults as
 * src/Database.php); the database name gains a "_test" suffix unless
 * it already ends in "_test", and the database is created if missing,
 * so tests never truncate the development database.
 */
final class TestDatabase
{
    private static ?PDO $pdo = null;

    /** @return array{host: string, port: string, user: string, password: string, database: string} */
    public static function settings(): array
    {
        $dbName = self::envValue('DB_NAME', 'sync');

        return [
            'host' => self::envValue('DB_HOST', 'localhost'),
            'port' => self::envValue('DB_PORT', '5432'),
            'user' => self::envValue('DB_USER', 'sync'),
            'password' => self::envValue('DB_PASSWORD', 'sync'),
            'database' => str_ends_with($dbName, '_test') ? $dbName : $dbName . '_test',
        ];
    }

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $settings = self::settings();

        if (preg_match('/^[A-Za-z0-9_]+$/', $settings['database']) !== 1) {
            throw new RuntimeException("Refusing to use test database name: {$settings['database']}");
        }

        $admin = new PDO(
            self::dsn($settings, 'postgres'),
            $settings['user'],
            $settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $stmt = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $stmt->execute([':name' => $settings['database']]);

        if ($stmt->fetchColumn() === false) {
            $admin->exec('CREATE DATABASE "' . $settings['database'] . '"');
        }

        self::$pdo = new PDO(
            self::dsn($settings, $settings['database']),
            $settings['user'],
            $settings['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $schema = file_get_contents(self::root() . '/src/schema.sql');

        if ($schema === false) {
            throw new RuntimeException('src/schema.sql could not be read');
        }

        self::$pdo->exec($schema);

        return self::$pdo;
    }

    public static function truncate(): void
    {
        self::pdo()->exec('TRUNCATE TABLE enrolments');
    }

    /** @param array{host: string, port: string} $settings */
    private static function dsn(array $settings, string $database): string
    {
        return 'pgsql:host=' . $settings['host']
            . ';port=' . $settings['port']
            . ';dbname=' . $database;
    }

    private static function envValue(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
