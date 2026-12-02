<?php

declare(strict_types=1);

/**
 * MedCare CRM - PDO connection factory and connection check (PHP 8.3).
 *
 * Builds connections with exactly the settings of config/db.php::db_connect(), so a successful
 * check here means the application will connect the same way:
 *  - credentials from migrated/.env via config/config.php (real environment variables win)
 *  - DB_NAME constant = DB_NAME_MIGRATED ?: DB_NAME  (medcare_php8_XX)
 *  - DB_PORT default 3306, legacy "host:port" in DB_HOST still accepted
 *  - DSN charset=utf8mb4
 *  - ERRMODE_EXCEPTION, EMULATE_PREPARES=false (CLAUDE.md rule 3), FETCH_ASSOC, STRINGIFY_FETCHES
 *  - SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'
 *
 * Differences from db_connect(), on purpose:
 *  - throws RuntimeException instead of exit(); a factory must not end the process
 *  - not a shared global; every create() returns a new connection
 *  - fixed connect timeout (CONNECT_TIMEOUT) instead of db_connect()'s DB_CONNECT_TIMEOUT setting
 *  - no circuit breaker: a connection check must always really try, even while db_connect()'s
 *    "database" breaker (config/CircuitBreaker.php) is open
 *
 * Safety (CLAUDE.md):
 *  - refuses DB_USER=root or an empty user
 *  - the password is never printed, logged or exposed by var_dump() (#[\SensitiveParameter], __debugInfo)
 *  - driver error messages pass through db_redact(), so quoted values never reach the output
 *  - host / database names are validated, so a value from .env cannot inject extra DSN options
 *  - the connection check is read-only (SELECTs on server variables and information_schema)
 *
 * Usage from code:
 *     require_once __DIR__ . '/../database/ConnectionFactory.php';
 *     $pdo = ConnectionFactory::fromEnvironment()->create();
 *
 * Usage from the CLI (from migrated/):
 *     php database/ConnectionFactory.php            # medcare_php8_XX  (what the PHP 8 app uses)
 *     php database/ConnectionFactory.php --legacy   # medcare_legacy_XX
 *     php database/ConnectionFactory.php --all      # both
 * Exit code 0 = every checked connection is OK, 1 = at least one failed.
 */

require_once __DIR__ . '/../config/db.php';

final readonly class ConnectionFactory
{
    public const string TARGET_MIGRATED = 'migrated';
    public const string TARGET_LEGACY   = 'legacy';

    /** Same default as db_connect(). */
    private const int DEFAULT_PORT = 3306;

    /** Seconds to wait for the TCP connect / handshake. */
    private const int CONNECT_TIMEOUT = 5;

    /** Tables defined by database/schema_php8_tables.sql and schema_legacy_tables.sql. */
    private const array EXPECTED_TABLES = [
        'tenants', 'users', 'patients', 'appointments', 'invoices', 'payments', 'audit_logs',
    ];

    public function __construct(
        private string $host,
        private int $port,
        private string $user,
        #[\SensitiveParameter] private string $password,
        private string $dbName,
    ) {
        if ($user === '' || strtolower($user) === 'root') {
            throw new InvalidArgumentException('DB_USER must be your traineeXX user, never root or empty (CLAUDE.md).');
        }
        if (preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])$/D', $host) !== 1) {
            throw new InvalidArgumentException('DB_HOST is missing or not a valid host name / IP address.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.');
        }
        if (preg_match('/^[A-Za-z0-9_]+$/D', $dbName) !== 1) {
            throw new InvalidArgumentException('Database name is missing or contains invalid characters.');
        }
    }

    /**
     * Factory using the same configuration as db_connect().
     *
     * TARGET_MIGRATED: the DB_NAME constant (DB_NAME_MIGRATED ?: DB_NAME), i.e. medcare_php8_XX.
     * TARGET_LEGACY:   the raw DB_NAME variable from .env, i.e. medcare_legacy_XX.
     */
    public static function fromEnvironment(string $target = self::TARGET_MIGRATED): self
    {
        [$host, $port] = self::resolveHostAndPort((string) DB_HOST, (defined('DB_PORT') && DB_PORT) ? (int) DB_PORT : self::DEFAULT_PORT);

        $dbName = match ($target) {
            self::TARGET_MIGRATED => (string) DB_NAME,
            self::TARGET_LEGACY   => self::legacyDatabaseName(),
            default               => throw new InvalidArgumentException(sprintf(
                "Unknown target '%s'; use '%s' or '%s'.",
                $target,
                self::TARGET_MIGRATED,
                self::TARGET_LEGACY
            )),
        };

        return new self($host, $port, (string) DB_USER, (string) DB_PASS, $dbName);
    }

    /**
     * Opens a new connection with the db_connect() settings.
     *
     * @throws RuntimeException With a redacted driver message; the password is never included.
     */
    public function create(): PDO
    {
        try {
            $pdo = new PDO($this->dsn(), $this->user, $this->password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES  => true,
                PDO::ATTR_TIMEOUT            => self::CONNECT_TIMEOUT,
            ]);
            $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
        } catch (PDOException $e) {
            // The PDOException is deliberately not chained: its message and trace are unredacted.
            throw new RuntimeException(sprintf(
                'Connection to %s failed: SQLSTATE[%s] %s',
                $this->dsn(),
                (string) $e->getCode(),
                db_redact($e->getMessage())
            ));
        }

        return $pdo;
    }

    /**
     * Connects and runs read-only checks. Never throws; failures are reported in 'error'.
     *
     * @return array{
     *     ok: bool,
     *     dsn: string,
     *     user: string,
     *     elapsed_ms: float,
     *     server_version?: string,
     *     database?: string,
     *     current_user?: string,
     *     sql_mode?: string,
     *     charset?: string,
     *     emulate_prepares?: bool,
     *     missing_tables?: list<string>,
     *     error?: string
     * }
     */
    public function testConnection(): array
    {
        $started = hrtime(true);
        $report  = ['ok' => false, 'dsn' => $this->dsn(), 'user' => $this->user];

        try {
            $pdo = $this->create();

            $info = $pdo->query(
                'SELECT VERSION() AS server_version, DATABASE() AS db, CURRENT_USER() AS current_user_name,'
                . ' @@SESSION.sql_mode AS session_sql_mode, @@SESSION.character_set_connection AS conn_charset'
            )->fetch();

            $placeholders = implode(', ', array_fill(0, count(self::EXPECTED_TABLES), '?'));
            $stmt = $pdo->prepare(
                'SELECT table_name FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')'
            );
            $stmt->execute(self::EXPECTED_TABLES);
            $found = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $missing = array_values(array_diff(self::EXPECTED_TABLES, $found));

            $report += [
                'server_version'   => (string) $info['server_version'],
                'database'         => (string) $info['db'],
                'current_user'     => (string) $info['current_user_name'],
                'sql_mode'         => (string) $info['session_sql_mode'],
                'charset'          => (string) $info['conn_charset'],
                'emulate_prepares' => (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES),
                'missing_tables'   => $missing,
            ];

            if ($missing !== []) {
                $report['error'] = 'Connected, but the schema is incomplete. Missing tables: ' . implode(', ', $missing);
            } else {
                $report['ok'] = true;
            }
        } catch (RuntimeException $e) {
            // create() already redacts; a PDOException (subclass) from the checks is redacted here.
            $report['error'] = $e instanceof PDOException ? db_redact($e->getMessage()) : $e->getMessage();
        }

        $report['elapsed_ms'] = round((hrtime(true) - $started) / 1e6, 1);

        return $report;
    }

    /** DSN in the same format as db_connect(); contains no credentials. */
    public function dsn(): string
    {
        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $this->host, $this->port, $this->dbName);
    }

    /**
     * Keeps the password out of var_dump() / print_r() output.
     *
     * @return array<string, string|int>
     */
    public function __debugInfo(): array
    {
        return [
            'host'     => $this->host,
            'port'     => $this->port,
            'user'     => $this->user,
            'password' => '[redacted]',
            'dbName'   => $this->dbName,
        ];
    }

    /**
     * Same rule as db_connect(): "host:port" in DB_HOST overrides DB_PORT.
     *
     * @return array{string, int}
     */
    private static function resolveHostAndPort(string $host, int $port): array
    {
        if (preg_match('/^([^:]+):(\d+)$/', $host, $m) === 1) {
            return [$m[1], (int) $m[2]];
        }

        return [$host, $port];
    }

    /**
     * The legacy DB is only known when .env keeps DB_NAME (legacy) and DB_NAME_MIGRATED apart.
     * In the php83 Docker container DB_NAME already holds the migrated name, so refuse to guess.
     */
    private static function legacyDatabaseName(): string
    {
        $legacy = (string) getenv('DB_NAME');

        if ($legacy === '' || $legacy === (string) DB_NAME) {
            throw new InvalidArgumentException(
                'Legacy database name is not configured separately: set DB_NAME=medcare_legacy_XX and '
                . 'DB_NAME_MIGRATED=medcare_php8_XX in migrated/.env.'
            );
        }

        return $legacy;
    }
}

/*
 * CLI connection check. Runs only when this file is executed directly
 * (php database/ConnectionFactory.php), never when it is require'd.
 */
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    $args = array_slice($argv ?? [], 1);

    $targets = match (true) {
        in_array('--all', $args, true)    => [ConnectionFactory::TARGET_MIGRATED, ConnectionFactory::TARGET_LEGACY],
        in_array('--legacy', $args, true) => [ConnectionFactory::TARGET_LEGACY],
        default                           => [ConnectionFactory::TARGET_MIGRATED],
    };

    $allOk = true;

    foreach ($targets as $target) {
        echo str_pad('', 60, '-'), PHP_EOL, 'Target: ', $target, PHP_EOL;

        try {
            $report = ConnectionFactory::fromEnvironment($target)->testConnection();
        } catch (InvalidArgumentException $e) {
            $report = ['ok' => false, 'error' => 'Configuration error: ' . $e->getMessage()];
        }

        foreach ($report as $key => $value) {
            if ($key === 'ok' || $key === 'error') {
                continue;
            }
            $shown = match (true) {
                is_bool($value)  => $value ? 'true' : 'false',
                is_array($value) => $value === [] ? '(none)' : implode(', ', $value),
                default          => (string) $value,
            };
            printf("  %-17s %s%s", $key, $shown, PHP_EOL);
        }

        if ($report['ok']) {
            echo '  RESULT            OK', PHP_EOL;
        } else {
            $allOk = false;
            echo '  RESULT            FAILED', PHP_EOL, '  error             ', $report['error'] ?? 'unknown', PHP_EOL;
        }
    }

    exit($allOk ? 0 : 1);
}
