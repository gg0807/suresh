<?php

declare(strict_types=1);

/**
 * MedCare CRM - Database access layer (PHP 8.x, PDO, MariaDB 12 / MySQL 8).
 *
 * Replaces the removed mysql_* extension with PDO while keeping the legacy procedural
 * API (db_connect, db_query, db_fetch_all, db_escape, db_last_insert_id, db_affected_rows)
 * so existing callers keep working. New code should pass $params to db_query() instead
 * of building SQL with db_escape().
 *
 * Compatibility choices (behaviour-preserving, per CLAUDE.md "keep PHP 8 compat fixes
 * separate from refactoring"):
 *  - ATTR_STRINGIFY_FETCHES: rows come back as strings, exactly like mysql_fetch_assoc().
 *  - sql_mode NO_ENGINE_SUBSTITUTION: same relaxed mode as legacy. Strict mode is a separate
 *    change once callers stop writing '0000-00-00' (see PatientManager::createPatient()).
 *  - db_query() still returns false on failure instead of throwing.
 *
 * Resilience (config/CircuitBreaker.php):
 *  - db_connect() is guarded by the "database" circuit breaker. After repeated connect failures it answers
 *    HTTP 503 + Retry-After immediately instead of letting every request wait on a dead server.
 *  - Connect timeout DB_CONNECT_TIMEOUT (default 5 s) so a failure is detected in seconds, not minutes.
 */

require_once dirname(__FILE__) . '/config.php';
require_once dirname(__FILE__) . '/CircuitBreaker.php';

/** @var PDO|null $db_conn Shared connection (legacy global name kept). */
$db_conn = null;

/** @var PDOStatement|null $db_last_stmt Last executed statement, for db_affected_rows(). */
$db_last_stmt = null;

/**
 * Returns the shared PDO connection, opening it on first use.
 */
function db_connect(): PDO
{
    global $db_conn;
    if ($db_conn instanceof PDO) {
        return $db_conn;
    }

    $host = (string) DB_HOST;
    $port = (defined('DB_PORT') && DB_PORT) ? (int) DB_PORT : 3306;

    // Legacy configs sometimes used "host:port".
    if (preg_match('/^([^:]+):(\d+)$/', $host, $m) === 1) {
        $host = $m[1];
        $port = (int) $m[2];
    }

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, (string) DB_NAME);

    $timeout = filter_var(getenv('DB_CONNECT_TIMEOUT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 5;

    $breaker = CircuitBreaker::for(CircuitBreaker::DATABASE);
    if (!$breaker->allowRequest()) {
        // Circuit open: fail fast without touching the network (the transition was logged once).
        db_unavailable($breaker->retryAfterSeconds());
    }

    try {
        $db_conn = new PDO($dsn, (string) DB_USER, (string) DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES  => true,
            PDO::ATTR_TIMEOUT            => $timeout,
        ]);
        $db_conn->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
    } catch (PDOException $e) {
        $db_conn = null;
        $breaker->recordFailure();
        // Details go to the server log only; never echo connection details to the browser.
        error_log('[DB CONNECT ERROR] ' . db_redact($e->getMessage()));
        db_unavailable(max(1, $breaker->retryAfterSeconds()));
    }

    $breaker->recordSuccess();

    return $db_conn;
}

/**
 * Ends the request when the database cannot be used: 503 (temporary) + Retry-After, generic text only.
 */
function db_unavailable(int $retryAfterSeconds): never
{
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(503);
        header('Retry-After: ' . max(1, $retryAfterSeconds));
    }

    exit('Database connection failed. Please try again shortly.');
}

/**
 * Runs a statement. Use $params with ? or :name placeholders for any user input.
 *
 * @param array<int|string, mixed> $params
 * @return PDOStatement|false Statement on success (truthy, also for INSERT/UPDATE), false on error.
 */
function db_query(string $sql, array $params = []): PDOStatement|false
{
    global $db_last_stmt;
    $db_last_stmt = null;

    try {
        $pdo = db_connect();
        if ($params === []) {
            $stmt = $pdo->query($sql);
        } else {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
        $db_last_stmt = $stmt;

        return $stmt;
    } catch (PDOException $e) {
        // PII: quoted literals are redacted from both the error and the SQL before logging.
        error_log(sprintf(
            '[DB ERROR] SQLSTATE[%s] %s | SQL: %s',
            (string) $e->getCode(),
            db_redact($e->getMessage()),
            db_redact($sql)
        ));

        return false;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function db_fetch_all(PDOStatement|false|null $result): array
{
    if (!$result instanceof PDOStatement) {
        return [];
    }

    return $result->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Replacement for mysql_fetch_assoc(): next row, or false when there are no more rows.
 *
 * @return array<string, mixed>|false
 */
function db_fetch_assoc(PDOStatement|false|null $result): array|false
{
    if (!$result instanceof PDOStatement) {
        return false;
    }

    return $result->fetch(PDO::FETCH_ASSOC);
}

/**
 * Replacement for mysql_num_rows(). Reliable for SELECT on MySQL/MariaDB because
 * pdo_mysql buffers result sets by default.
 */
function db_num_rows(PDOStatement|false|null $result): int
{
    if (!$result instanceof PDOStatement) {
        return 0;
    }

    return $result->rowCount();
}

/**
 * Legacy escaping for SQL built by string concatenation (value goes inside '...').
 *
 * @deprecated Pass values as db_query($sql, $params) instead.
 */
function db_escape(mixed $value): string
{
    // PDO::quote() returns 'escaped'; callers add their own quotes, so strip ours.
    $quoted = db_connect()->quote((string) $value);

    return substr($quoted, 1, -1);
}

function db_last_insert_id(): int
{
    return (int) db_connect()->lastInsertId();
}

/**
 * Rows affected by the last db_query() call; -1 if it failed (same as mysql_affected_rows()).
 */
function db_affected_rows(): int
{
    global $db_last_stmt;

    return $db_last_stmt instanceof PDOStatement ? $db_last_stmt->rowCount() : -1;
}

/**
 * Transactions for multi-table writes (CLAUDE.md rule 3, MED-103).
 */
function db_begin_transaction(): bool
{
    return db_connect()->beginTransaction();
}

function db_commit(): bool
{
    return db_connect()->commit();
}

function db_rollback(): bool
{
    $pdo = db_connect();

    return $pdo->inTransaction() ? $pdo->rollBack() : false;
}

/**
 * Masks quoted literals ('...' and "...") so patient data / card numbers never reach the logs.
 */
function db_redact(string $text): string
{
    return (string) preg_replace(['/\'(?:[^\'\\\\]|\\\\.)*\'/s', '/"(?:[^"\\\\]|\\\\.)*"/s'], ["'?'", '"?"'], $text);
}
