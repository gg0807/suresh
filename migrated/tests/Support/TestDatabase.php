<?php

declare(strict_types=1);

namespace MedCare\Tests\Support;

use LogicException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Isolated PDO connection for integration tests.
 *
 * Database selection (from migrated/.env or real env vars):
 *   1. DB_NAME_TEST     - dedicated test DB, e.g. medcare_php8_trainer. Created if missing
 *                         (requires CREATE privilege) and loaded with schema_php8_tables.sql.
 *   2. DB_NAME_MIGRATED - fallback, e.g. medcare_php8_15. Tests stay isolated by inserting
 *                         their own fixture tenants inside a transaction that is rolled back.
 *
 * Safety guards (CLAUDE.md):
 *   - Refuses DB_USER=root.
 *   - Refuses any medcare_legacy_* database or the legacy DB_NAME.
 *   - PDO::ATTR_EMULATE_PREPARES => false, ERRMODE_EXCEPTION.
 */
final class TestDatabase
{
    private static ?PDO $pdo = null;
    private static ?string $unavailableReason = null;

    public static function connect(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        if (self::$unavailableReason !== null) {
            throw new DatabaseUnavailable(self::$unavailableReason);
        }

        $user     = (string) getenv('DB_USER');
        $testName = (string) getenv('DB_NAME_TEST');
        $dbName   = $testName !== '' ? $testName : (string) getenv('DB_NAME_MIGRATED');

        self::assertSafeTarget($user, $dbName);

        if (!extension_loaded('pdo_mysql')) {
            self::giveUp('pdo_mysql extension is not loaded.');
        }

        $host = (string) (getenv('DB_HOST') ?: '127.0.0.1');
        $port = (string) (getenv('DB_PORT') ?: '3306');

        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port),
                $user,
                (string) getenv('DB_PASS'),
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT            => 5,
                ]
            );
        } catch (PDOException $e) {
            self::giveUp(sprintf('Cannot connect to %s:%s as %s: %s', $host, $port, $user, $e->getMessage()));
        }

        if ($testName !== '') {
            try {
                $pdo->exec(sprintf(
                    'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    $dbName
                ));
            } catch (PDOException $e) {
                self::giveUp(sprintf(
                    'Cannot create test database %s (ask an admin to CREATE it and GRANT %s on it, '
                    . 'or unset DB_NAME_TEST to fall back to DB_NAME_MIGRATED): %s',
                    $dbName,
                    $user,
                    $e->getMessage()
                ));
            }
        }

        try {
            $pdo->exec(sprintf('USE `%s`', $dbName));
        } catch (PDOException $e) {
            self::giveUp(sprintf('Cannot select database %s: %s', $dbName, $e->getMessage()));
        }

        if (!self::hasPatientsTable($pdo, $dbName)) {
            self::loadSchema($pdo);
        }

        return self::$pdo = $pdo;
    }

    private static function assertSafeTarget(string $user, string $dbName): void
    {
        if ($user === '' || strtolower($user) === 'root') {
            throw new LogicException('Tests must run as a traineeXX user, never root or an empty DB_USER.');
        }
        if (preg_match('/^[A-Za-z0-9_]+$/', $dbName) !== 1) {
            throw new LogicException('DB_NAME_TEST / DB_NAME_MIGRATED is missing or contains invalid characters.');
        }
        $legacyName = (string) getenv('DB_NAME');
        if (str_starts_with(strtolower($dbName), 'medcare_legacy') || ($legacyName !== '' && $dbName === $legacyName)) {
            throw new LogicException(sprintf('Refusing to run tests against legacy database %s.', $dbName));
        }
    }

    private static function hasPatientsTable(PDO $pdo, string $dbName): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, 'patients']);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Applies database/schema_php8_tables.sql (CREATE TABLE IF NOT EXISTS only, no seed data).
     * DDL implicitly commits, so this runs once here and never inside a test transaction.
     */
    private static function loadSchema(PDO $pdo): void
    {
        $schemaFile = dirname(__DIR__, 2) . '/database/schema_php8_tables.sql';
        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            throw new RuntimeException('Cannot read ' . $schemaFile);
        }

        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }
    }

    private static function giveUp(string $reason): never
    {
        self::$unavailableReason = $reason;
        throw new DatabaseUnavailable($reason);
    }
}
