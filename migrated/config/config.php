<?php

declare(strict_types=1);

/**
 * MedCare CRM - Application configuration (PHP 8.3)
 *
 * Loaded first by every entry point, class and CLI tool. All settings come from environment variables;
 * migrated/.env only fills in what the real environment (Docker Compose, CI) does not set. .env lives
 * outside public/, so it is never served to the browser.
 *
 * PHP 5.6 -> 8.3 migration of the legacy config (composer.json: "php": "^8.3"):
 *  1. declare(strict_types=1); __DIR__ instead of dirname(__FILE__).
 *  2. Error handling. Legacy: error_reporting(E_ALL ^ E_NOTICE ^ E_DEPRECATED) + display_errors=1 hid every
 *     PHP 8 deprecation / "Undefined array key" notice and printed errors (paths, SQL fragments, request
 *     data) into the browser - a PII leak path (CLAUDE.md rule 2). Now: E_ALL is reported, errors are
 *     LOGGED (server log / docker logs) and only displayed when APP_DEBUG=true. CLI tools (PHPUnit,
 *     tests/tests.php, bin/queue_worker.php) keep the CLI's own display settings.
 *  3. Typed settings. getenv() returned false for a missing variable and every value was an untyped string.
 *     AppConfig (readonly class, typed class constants - PHP 8.2 / 8.3) parses and validates each value
 *     once: DB_PORT is an int, missing strings are ''.
 *  4. Fail fast (CLAUDE.md "never use root"): DB_USER=root, a non-numeric / out-of-range DB_PORT or a DB
 *     name that could inject DSN options stop the request with a generic 500 (web) or an exception (CLI)
 *     instead of half-working.
 *  5. Secrets: DB_PASS and LEGACY_CRYPTO_KEY are #[\SensitiveParameter] (kept out of stack traces) and
 *     redacted by AppConfig::__debugInfo().
 *  6. LEGACY_CRYPTO_KEY can now come from the environment. Its default is still the legacy static key, so
 *     notes encrypted before the migration keep decrypting (rotating it is a separate security change).
 *  7. Timezone from APP_TIMEZONE (validated; default Asia/Singapore, as before).
 *
 * Backwards compatible: the legacy constants keep their names and values - APP_NAME, APP_VERSION,
 * TAX_RATE, DB_HOST, DB_PORT, DB_USER, DB_PASS, DB_NAME, LOG_FILE, LEGACY_CRYPTO_KEY - so config/db.php,
 * includes/helpers.php, database/ConnectionFactory.php and the public/ pages work unchanged. TAX_RATE stays
 * a global constant (tests/BaselineInvoiceHelperTest.php pins it as the default of calculate_invoice_total()).
 * New code should prefer app_config().
 *
 * Settings read here (redis.php, rabbitmq.php and CircuitBreaker.php read their own REDIS_*, RABBITMQ_*
 * and CIRCUIT_BREAKER_* variables):
 *     APP_DEBUG          true|false   default false   show PHP errors in the browser (local development only)
 *     APP_TIMEZONE       tz name      default Asia/Singapore
 *     DB_HOST            host / IP    ("host:port" still accepted by db_connect())
 *     DB_PORT            1-65535      default 3306
 *     DB_USER            traineeXX    never root (CLAUDE.md)
 *     DB_PASS            password     used exactly as given (not trimmed)
 *     DB_NAME_MIGRATED   medcare_php8_XX    the PHP 8 app's database...
 *     DB_NAME            medcare_legacy_XX  ...falls back to DB_NAME (Docker maps DB_NAME_MIGRATED -> DB_NAME)
 *     LEGACY_CRYPTO_KEY  string       default: legacy static key (see 6.)
 */

// ---------------------------------------------------------------------------------------------
// Environment helpers
// ---------------------------------------------------------------------------------------------

/**
 * Loads KEY=VALUE pairs from migrated/.env for local runs (php -S, CLI).
 * Variables already set in the real environment always win. Matching surrounding quotes are stripped
 * (DB_PASS='abc#123' -> abc#123); lines whose key is not a plain variable name are ignored.
 */
function medcare_load_env(string $file): void
{
    if (!is_readable($file)) {
        return;
    }

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = array_map(trim(...), explode('=', $line, 2));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1) {
            continue;
        }
        if (strlen($value) >= 2 && ($value[0] === "'" || $value[0] === '"') && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv($key . '=' . $value);
        }
    }
}

/** Trimmed environment value; $default when the variable is missing or blank. */
function medcare_env(string $key, string $default = ''): string
{
    $value = getenv($key);

    return $value === false || trim($value) === '' ? $default : trim($value);
}

/** true / false / 1 / 0 / yes / no / on / off; anything else (or missing) gives $default. */
function medcare_env_bool(string $key, bool $default): bool
{
    $value = medcare_env($key);
    if ($value === '') {
        return $default; // filter_var('') would return false, not null, and ignore the default
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
}

/**
 * Report everything; in web requests log errors and display them only in debug mode.
 * CLI (PHPUnit, the pre-launch gate, the queue worker) keeps its own display settings so test and
 * worker diagnostics still reach the terminal.
 */
function medcare_configure_error_handling(bool $debug): void
{
    error_reporting(E_ALL);

    if (PHP_SAPI === 'cli') {
        return;
    }

    ini_set('display_errors', $debug ? '1' : '0');
    ini_set('display_startup_errors', $debug ? '1' : '0');
    ini_set('log_errors', '1');
}

// ---------------------------------------------------------------------------------------------
// Typed configuration
// ---------------------------------------------------------------------------------------------

final readonly class AppConfig
{
    public const string APP_NAME         = 'MedCare CRM';
    public const string APP_VERSION      = '5.7.2-legacy'; // product version - not the PHP version!
    public const float  TAX_RATE         = 0.09;           // 9% GST (MED-103: tax order pending Finance)
    public const string DEFAULT_TIMEZONE = 'Asia/Singapore';
    public const int    DEFAULT_DB_PORT  = 3306;

    /** Legacy static key: kept as the default so notes encrypted before the migration still decrypt. */
    private const string LEGACY_CRYPTO_KEY_DEFAULT = 'medcare_static_key_2015';

    public function __construct(
        public bool $debug,
        public string $timezone,
        public string $dbHost,
        public int $dbPort,
        public string $dbUser,
        #[\SensitiveParameter] public string $dbPass,
        public string $dbName,
        public string $logFile,
        #[\SensitiveParameter] public string $legacyCryptoKey,
    ) {
        if (strtolower($dbUser) === 'root') {
            throw new InvalidArgumentException('DB_USER must be your traineeXX user, never root (CLAUDE.md).');
        }
        if ($dbPort < 1 || $dbPort > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.');
        }
        // The name goes into the PDO DSN: only plain identifiers, so ";unix_socket=..." cannot be injected.
        if ($dbName !== '' && preg_match('/^[A-Za-z0-9_]+$/D', $dbName) !== 1) {
            throw new InvalidArgumentException('DB_NAME_MIGRATED / DB_NAME contains invalid characters.');
        }
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown timezone "%s".', $timezone));
        }
    }

    /**
     * @throws InvalidArgumentException For settings that must not be guessed (root user, bad port, bad DB name).
     */
    public static function fromEnvironment(): self
    {
        $port = filter_var(
            medcare_env('DB_PORT', (string) self::DEFAULT_DB_PORT),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]
        );
        if ($port === false) {
            throw new InvalidArgumentException('DB_PORT must be a number between 1 and 65535.');
        }

        // A wrong timezone only shifts displayed times: log it and keep the legacy default.
        $timezone = medcare_env('APP_TIMEZONE', self::DEFAULT_TIMEZONE);
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            error_log(sprintf('[CONFIG] Unknown APP_TIMEZONE "%s"; using %s.', $timezone, self::DEFAULT_TIMEZONE));
            $timezone = self::DEFAULT_TIMEZONE;
        }

        return new self(
            debug:           medcare_env_bool('APP_DEBUG', false),
            timezone:        $timezone,
            dbHost:          medcare_env('DB_HOST'),
            dbPort:          $port,
            dbUser:          medcare_env('DB_USER'),
            dbPass:          (string) getenv('DB_PASS'),
            // The PHP 8 app uses the migrated DB. .env's DB_NAME is the legacy DB (medcare_legacy_XX);
            // Docker maps DB_NAME_MIGRATED -> DB_NAME, so either way this resolves to medcare_php8_XX.
            dbName:          medcare_env('DB_NAME_MIGRATED') ?: medcare_env('DB_NAME'),
            logFile:         dirname(__DIR__) . '/logs/app.log',
            legacyCryptoKey: medcare_env('LEGACY_CRYPTO_KEY', self::LEGACY_CRYPTO_KEY_DEFAULT),
        );
    }

    /**
     * Keeps secrets out of var_dump() / print_r() output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'debug'           => $this->debug,
            'timezone'        => $this->timezone,
            'dbHost'          => $this->dbHost,
            'dbPort'          => $this->dbPort,
            'dbUser'          => $this->dbUser,
            'dbPass'          => $this->dbPass === '' ? '' : '[redacted]',
            'dbName'          => $this->dbName,
            'logFile'         => $this->logFile,
            'legacyCryptoKey' => '[redacted]',
        ];
    }
}

/**
 * The application's configuration, parsed once per request / process (same pattern as db_connect()).
 *
 * @throws InvalidArgumentException See AppConfig::fromEnvironment().
 */
function app_config(): AppConfig
{
    static $config = null;

    return $config ??= AppConfig::fromEnvironment();
}

// ---------------------------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------------------------

medcare_load_env(dirname(__DIR__) . '/.env');

// Before anything can fail, so a configuration error is never printed to the browser.
medcare_configure_error_handling(medcare_env_bool('APP_DEBUG', false));

try {
    $medcareConfig = app_config();
} catch (InvalidArgumentException $e) {
    // The message names the setting only - never a value or a secret.
    error_log('[CONFIG] ' . $e->getMessage());

    if (PHP_SAPI === 'cli') {
        throw $e; // PHPUnit, tests/tests.php and CLI tools report it themselves
    }

    http_response_code(500);
    exit('Configuration error. See the server log.');
}

date_default_timezone_set($medcareConfig->timezone);

// Legacy constants (unchanged names and values; see header).
const APP_NAME    = AppConfig::APP_NAME;
const APP_VERSION = AppConfig::APP_VERSION;
const TAX_RATE    = AppConfig::TAX_RATE;

define('DB_HOST', $medcareConfig->dbHost);
define('DB_PORT', $medcareConfig->dbPort);
define('DB_USER', $medcareConfig->dbUser);
define('DB_PASS', $medcareConfig->dbPass);
define('DB_NAME', $medcareConfig->dbName);
define('LOG_FILE', $medcareConfig->logFile);
define('LEGACY_CRYPTO_KEY', $medcareConfig->legacyCryptoKey);

unset($medcareConfig);
