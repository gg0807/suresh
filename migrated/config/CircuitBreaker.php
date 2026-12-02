<?php

declare(strict_types=1);

/**
 * MedCare CRM - circuit breaker for external dependencies (PHP 8.3).
 *
 * Why: PHP shares nothing between requests. Without a breaker, every request to a dead MariaDB / Redis /
 * RabbitMQ waits for the full connect timeout, Apache workers pile up and the whole site stalls. The breaker
 * remembers failures ACROSS requests and makes callers fail fast while a dependency is down:
 *
 *     CLOSED ──(failure_threshold failures within window_seconds)──> OPEN
 *     OPEN   ──(open_seconds elapsed; exactly one request is let through as a probe)──> HALF_OPEN
 *     HALF_OPEN ──(probe succeeds)──> CLOSED          HALF_OPEN ──(probe fails)──> OPEN (timer restarts)
 *
 * Breakers in use:
 *     database  config/db.php::db_connect()   open -> HTTP 503 + Retry-After at once, no connect attempt
 *     redis     config/redis.php RedisCache    open -> cache miss (fail-open), no connect attempt
 *     rabbitmq  config/rabbitmq.php publisher  open -> event logged for replay, no connect attempt
 * The queue worker and database/ConnectionFactory.php deliberately bypass the breakers: the worker relies
 * on Docker's restart policy, and the connection check must always really try.
 *
 * Settings (migrated/.env or real environment variables, which always win):
 *     CIRCUIT_BREAKER_ENABLED            true|false   default true
 *     CIRCUIT_BREAKER_FAILURE_THRESHOLD  >= 1         default 5
 *     CIRCUIT_BREAKER_OPEN_SECONDS       >= 1         default 30
 *     CIRCUIT_BREAKER_WINDOW_SECONDS     >= 1         default 60
 *     CIRCUIT_BREAKER_<NAME>_<SETTING>   per-breaker override, e.g. CIRCUIT_BREAKER_DATABASE_OPEN_SECONDS=10
 *     CIRCUIT_BREAKER_STORE              file|memory  default file   (memory = per process only)
 *     CIRCUIT_BREAKER_DIR                directory    default <sys temp>/medcare-circuit
 *                                                     (Docker: /var/lib/medcare/circuit, see Dockerfile.php83)
 *
 * Status / reset from the CLI (from migrated/):
 *     php config/CircuitBreaker.php                    # composer circuit:status
 *     php config/CircuitBreaker.php --reset            # composer circuit:reset   (all breakers)
 *     php config/CircuitBreaker.php --reset=redis
 *     Docker: docker exec -u www-data medcare_php83 php config/CircuitBreaker.php
 *
 * Safety (CLAUDE.md, docs/architecture.md)
 *  - The breaker itself can never take the app down: if its state cannot be read or written it behaves as
 *    CLOSED (every call allowed) and logs the problem once per process.
 *  - Logs contain breaker names, states, counters and timings only - never hosts' credentials, SQL, or PII.
 *  - Breakers are per dependency, not per tenant: an outage of the shared database affects every clinic, so
 *    tenant data is never involved in breaker state.
 *  - State updates are last-writer-wins (no global lock): under heavy concurrency a failure can be counted
 *    late, which only delays tripping by a request or two. The half-open probe IS exclusive (atomic file
 *    create), so a recovering dependency gets a single probe instead of a thundering herd.
 */

require_once __DIR__ . '/config.php';

enum CircuitState: string
{
    case Closed   = 'closed';
    case Open     = 'open';
    case HalfOpen = 'half_open';
}

/** Thrown by CircuitBreaker::call() when the circuit is open and no fallback was given. */
final class CircuitOpenException extends RuntimeException
{
    public function __construct(public readonly string $breaker, public readonly int $retryAfterSeconds)
    {
        parent::__construct(sprintf('Circuit "%s" is open; retry in %d s.', $breaker, $retryAfterSeconds));
    }
}

/**
 * Persistence for breaker state. Records: {state, failures, opened_at, last_failure_at}.
 */
interface CircuitBreakerStore
{
    /** @return array<string, mixed>|null */
    public function load(string $name): ?array;

    /** @param array<string, mixed> $record */
    public function save(string $name, array $record): void;

    /** Atomically claims the half-open probe: true for exactly one caller until released or $ttlSeconds old. */
    public function claimProbe(string $name, int $ttlSeconds): bool;

    public function releaseProbe(string $name): void;
}

/**
 * One small JSON file per breaker, shared by every PHP process on the host / container.
 * Writes go to a temp file + rename(), so a reader never sees a half-written record.
 */
final class FileCircuitBreakerStore implements CircuitBreakerStore
{
    public function __construct(private readonly string $directory)
    {
        if ($directory === '') {
            throw new InvalidArgumentException('CIRCUIT_BREAKER_DIR must not be empty.');
        }
    }

    public function load(string $name): ?array
    {
        $raw = @file_get_contents($this->path($name, 'json'));
        if ($raw === false || $raw === '') {
            return null;
        }

        try {
            $record = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null; // corrupt file: treated as a fresh, closed breaker
        }

        return is_array($record) ? $record : null;
    }

    public function save(string $name, array $record): void
    {
        $this->ensureDirectory();

        $target = $this->path($name, 'json');
        $temp   = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($temp, json_encode($record, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Cannot write circuit breaker state in ' . $this->directory);
        }
        @chmod($temp, 0664); // group-writable: Apache (www-data) and a CLI reset share the files
        if (!@rename($temp, $target)) {
            @unlink($temp);
            throw new RuntimeException('Cannot replace circuit breaker state in ' . $this->directory);
        }
    }

    public function claimProbe(string $name, int $ttlSeconds): bool
    {
        $this->ensureDirectory();
        $path = $this->path($name, 'probe');

        // A probe that never reported back (process killed mid-request) must not block recovery forever.
        $created = @filemtime($path);
        if ($created !== false && time() - $created >= $ttlSeconds) {
            @unlink($path);
        }

        $handle = @fopen($path, 'x'); // atomic: fails if another process already holds the probe
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        @chmod($path, 0664);

        return true;
    }

    public function releaseProbe(string $name): void
    {
        @unlink($this->path($name, 'probe'));
    }

    private function path(string $name, string $extension): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 02775, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create circuit breaker directory ' . $this->directory);
        }
    }
}

/** Per-process state only (CLI tools, tests, or when no writable directory exists). */
final class MemoryCircuitBreakerStore implements CircuitBreakerStore
{
    /** @var array<string, array<string, mixed>> */
    private array $records = [];

    /** @var array<string, int> */
    private array $probes = [];

    public function load(string $name): ?array
    {
        return $this->records[$name] ?? null;
    }

    public function save(string $name, array $record): void
    {
        $this->records[$name] = $record;
    }

    public function claimProbe(string $name, int $ttlSeconds): bool
    {
        if (isset($this->probes[$name]) && time() - $this->probes[$name] < $ttlSeconds) {
            return false;
        }
        $this->probes[$name] = time();

        return true;
    }

    public function releaseProbe(string $name): void
    {
        unset($this->probes[$name]);
    }
}

final class CircuitBreaker
{
    public const string DATABASE = 'database';
    public const string REDIS    = 'redis';
    public const string RABBITMQ = 'rabbitmq';

    /** Breakers the CLI reports on. */
    public const array SERVICES = [self::DATABASE, self::REDIS, self::RABBITMQ];

    private const int DEFAULT_FAILURE_THRESHOLD = 5;
    private const int DEFAULT_OPEN_SECONDS      = 30;
    private const int DEFAULT_WINDOW_SECONDS    = 60;

    /** @var array<string, self> Shared per process, like db_connect()'s connection. */
    private static array $instances = [];

    private static ?CircuitBreakerStore $sharedStore = null;

    /** True while this process holds the half-open probe. */
    private bool $holdsProbe = false;

    /** Store problems are logged once per process, then the breaker silently behaves as closed. */
    private bool $storeErrorLogged = false;

    public function __construct(
        public readonly string $name,
        private readonly CircuitBreakerStore $store,
        private readonly int $failureThreshold = self::DEFAULT_FAILURE_THRESHOLD,
        private readonly int $openSeconds = self::DEFAULT_OPEN_SECONDS,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        private readonly bool $enabled = true,
    ) {
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Circuit breaker names must be lower-case identifiers.');
        }
        if ($failureThreshold < 1 || $openSeconds < 1 || $windowSeconds < 1) {
            throw new InvalidArgumentException('Circuit breaker threshold and timings must be >= 1.');
        }
    }

    /**
     * Shared, environment-configured breaker for a dependency. Never throws: invalid settings are logged
     * and replaced by the defaults, because a misconfigured breaker must not take the site down.
     */
    public static function for(string $name): self
    {
        if (isset(self::$instances[$name])) {
            return self::$instances[$name];
        }

        $setting = static function (string $setting, int $default) use ($name): int {
            foreach (['CIRCUIT_BREAKER_' . strtoupper(strtr($name, '-', '_')) . '_' . $setting, 'CIRCUIT_BREAKER_' . $setting] as $key) {
                $value = getenv($key);
                if ($value !== false && trim($value) !== '') {
                    $int = filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($int === false) {
                        error_log(sprintf('[CIRCUIT] %s must be an integer >= 1; using %d.', $key, $default));

                        return $default;
                    }

                    return $int;
                }
            }

            return $default;
        };

        $enabled = getenv('CIRCUIT_BREAKER_ENABLED');

        return self::$instances[$name] = new self(
            name:             $name,
            store:            self::sharedStore(),
            failureThreshold: $setting('FAILURE_THRESHOLD', self::DEFAULT_FAILURE_THRESHOLD),
            openSeconds:      $setting('OPEN_SECONDS', self::DEFAULT_OPEN_SECONDS),
            windowSeconds:    $setting('WINDOW_SECONDS', self::DEFAULT_WINDOW_SECONDS),
            enabled:          $enabled === false || trim($enabled) === '' || filter_var($enabled, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /** Store selected by CIRCUIT_BREAKER_STORE / CIRCUIT_BREAKER_DIR, shared by every breaker in the process. */
    public static function sharedStore(): CircuitBreakerStore
    {
        if (self::$sharedStore !== null) {
            return self::$sharedStore;
        }

        $type = strtolower(trim((string) getenv('CIRCUIT_BREAKER_STORE'))) ?: 'file';
        if ($type === 'memory') {
            return self::$sharedStore = new MemoryCircuitBreakerStore();
        }
        if ($type !== 'file') {
            error_log(sprintf('[CIRCUIT] Unknown CIRCUIT_BREAKER_STORE "%s"; using file.', $type));
        }

        $directory = trim((string) getenv('CIRCUIT_BREAKER_DIR'));
        if ($directory === '') {
            $directory = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'medcare-circuit';
        }

        return self::$sharedStore = new FileCircuitBreakerStore($directory);
    }

    // -----------------------------------------------------------------------------------------
    // Guarding a call
    // -----------------------------------------------------------------------------------------

    /**
     * Ask before calling the dependency. false = fail fast now (circuit open, or another request is probing).
     * A true answer must be followed by recordSuccess() or recordFailure().
     */
    public function allowRequest(): bool
    {
        if (!$this->enabled) {
            return true;
        }

        $record = $this->load();
        if ($record['state'] === CircuitState::Closed->value) {
            return true;
        }
        if ($this->holdsProbe) {
            return true; // this process is the probe; let it finish its own work
        }
        if (microtime(true) - $record['opened_at'] < $this->openSeconds) {
            return false;
        }

        // Cool-down over: exactly one request probes the dependency, the others keep failing fast.
        if (!$this->claimProbe()) {
            return false;
        }
        $this->holdsProbe = true;

        if ($record['state'] !== CircuitState::HalfOpen->value) {
            $this->save(['state' => CircuitState::HalfOpen->value] + $record);
            error_log(sprintf('[CIRCUIT] %s HALF_OPEN: probing after %d s open.', $this->name, $this->openSeconds));
        }

        return true;
    }

    public function recordSuccess(): void
    {
        if (!$this->enabled) {
            return;
        }

        $record = $this->load();

        // Hot path (healthy dependency): pure read, no write.
        if ($record['state'] !== CircuitState::Closed->value || $record['failures'] > 0) {
            $this->save(self::closedRecord());
            if ($record['state'] !== CircuitState::Closed->value) {
                error_log(sprintf('[CIRCUIT] %s CLOSED: dependency recovered.', $this->name));
            }
        }

        $this->releaseProbe();
    }

    public function recordFailure(): void
    {
        if (!$this->enabled) {
            return;
        }

        $now    = microtime(true);
        $record = $this->load();

        if ($this->holdsProbe || $record['state'] === CircuitState::HalfOpen->value) {
            $this->save([
                'state'           => CircuitState::Open->value,
                'failures'        => $record['failures'] + 1,
                'opened_at'       => $now,
                'last_failure_at' => $now,
            ]);
            $this->releaseProbe();
            error_log(sprintf('[CIRCUIT] %s OPEN again: probe failed; failing fast for %d s.', $this->name, $this->openSeconds));

            return;
        }

        if ($record['state'] === CircuitState::Open->value) {
            return; // a request that started before the circuit opened; the timer keeps running
        }

        $failures = $now - $record['last_failure_at'] <= $this->windowSeconds ? $record['failures'] + 1 : 1;

        if ($failures >= $this->failureThreshold) {
            $this->save([
                'state'           => CircuitState::Open->value,
                'failures'        => $failures,
                'opened_at'       => $now,
                'last_failure_at' => $now,
            ]);
            error_log(sprintf(
                '[CIRCUIT] %s OPEN after %d failures within %d s; failing fast for %d s.',
                $this->name,
                $failures,
                $this->windowSeconds,
                $this->openSeconds
            ));

            return;
        }

        $this->save([
            'state'           => CircuitState::Closed->value,
            'failures'        => $failures,
            'opened_at'       => 0.0,
            'last_failure_at' => $now,
        ]);
    }

    /**
     * Runs $operation through the breaker.
     *
     * Without a fallback: throws CircuitOpenException when open, and rethrows the operation's exception.
     * With a fallback: returns $fallback($exception) instead, where $exception is the CircuitOpenException or
     * the operation's own Throwable.
     *
     * @template T
     * @param callable(): T                $operation
     * @param (callable(Throwable): T)|null $fallback
     * @return T
     */
    public function call(callable $operation, ?callable $fallback = null): mixed
    {
        if (!$this->allowRequest()) {
            $open = new CircuitOpenException($this->name, $this->retryAfterSeconds());
            if ($fallback !== null) {
                return $fallback($open);
            }
            throw $open;
        }

        try {
            $result = $operation();
        } catch (Throwable $e) {
            $this->recordFailure();
            if ($fallback !== null) {
                return $fallback($e);
            }
            throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    // -----------------------------------------------------------------------------------------
    // Introspection
    // -----------------------------------------------------------------------------------------

    public function state(): CircuitState
    {
        return CircuitState::from($this->load()['state']);
    }

    /** Seconds until the next probe is allowed; 0 when closed. Used for HTTP Retry-After. */
    public function retryAfterSeconds(): int
    {
        $record = $this->load();
        if ($record['state'] === CircuitState::Closed->value) {
            return 0;
        }

        return max(1, (int) ceil($this->openSeconds - (microtime(true) - $record['opened_at'])));
    }

    /** Forces the breaker closed (after an outage is fixed, or from the CLI). */
    public function reset(): void
    {
        $this->save(self::closedRecord());
        $this->releaseProbe();
    }

    /**
     * @return array{name: string, enabled: bool, state: string, failures: int, retry_after_s: int,
     *               failure_threshold: int, open_seconds: int, window_seconds: int}
     */
    public function snapshot(): array
    {
        $record = $this->load();

        return [
            'name'              => $this->name,
            'enabled'           => $this->enabled,
            'state'             => $record['state'],
            'failures'          => $record['failures'],
            'retry_after_s'     => $this->retryAfterSeconds(),
            'failure_threshold' => $this->failureThreshold,
            'open_seconds'      => $this->openSeconds,
            'window_seconds'    => $this->windowSeconds,
        ];
    }

    // -----------------------------------------------------------------------------------------
    // Internals - every store access is guarded: store trouble == closed breaker
    // -----------------------------------------------------------------------------------------

    /**
     * @return array{state: string, failures: int, opened_at: float, last_failure_at: float}
     */
    private function load(): array
    {
        try {
            $record = $this->store->load($this->name);
        } catch (Throwable $e) {
            $this->storeError('read', $e);
            $record = null;
        }

        if (
            !is_array($record)
            || !is_string($record['state'] ?? null)
            || CircuitState::tryFrom($record['state']) === null
            || !is_int($record['failures'] ?? null)
            || !is_int($record['opened_at'] ?? null) && !is_float($record['opened_at'] ?? null)
            || !is_int($record['last_failure_at'] ?? null) && !is_float($record['last_failure_at'] ?? null)
        ) {
            return self::closedRecord();
        }

        return [
            'state'           => $record['state'],
            'failures'        => $record['failures'],
            'opened_at'       => (float) $record['opened_at'],
            'last_failure_at' => (float) $record['last_failure_at'],
        ];
    }

    /** @param array<string, mixed> $record */
    private function save(array $record): void
    {
        try {
            $this->store->save($this->name, $record);
        } catch (Throwable $e) {
            $this->storeError('write', $e);
        }
    }

    private function claimProbe(): bool
    {
        try {
            return $this->store->claimProbe($this->name, $this->openSeconds);
        } catch (Throwable $e) {
            $this->storeError('probe', $e);

            return true; // cannot coordinate: let the request through rather than block recovery
        }
    }

    private function releaseProbe(): void
    {
        if (!$this->holdsProbe) {
            return;
        }
        $this->holdsProbe = false;

        try {
            $this->store->releaseProbe($this->name);
        } catch (Throwable $e) {
            $this->storeError('release', $e);
        }
    }

    /** @return array{state: string, failures: int, opened_at: float, last_failure_at: float} */
    private static function closedRecord(): array
    {
        return ['state' => CircuitState::Closed->value, 'failures' => 0, 'opened_at' => 0.0, 'last_failure_at' => 0.0];
    }

    private function storeError(string $operation, Throwable $e): void
    {
        if (!$this->storeErrorLogged) {
            $this->storeErrorLogged = true;
            error_log(sprintf('[CIRCUIT] %s state %s failed, breaker acts as closed: %s', $this->name, $operation, $e->getMessage()));
        }
    }
}

/*
 * CLI status / reset. Runs only when this file is executed directly, never when it is require'd.
 *     php config/CircuitBreaker.php [--reset | --reset=<name>]
 */
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    $reset = null;
    foreach (array_slice($argv ?? [], 1) as $arg) {
        if ($arg === '--reset') {
            $reset = CircuitBreaker::SERVICES;
        } elseif (str_starts_with($arg, '--reset=')) {
            $name = substr($arg, 8);
            if (!in_array($name, CircuitBreaker::SERVICES, true)) {
                fwrite(STDERR, sprintf("Unknown breaker '%s'; use one of: %s%s", $name, implode(', ', CircuitBreaker::SERVICES), PHP_EOL));
                exit(2);
            }
            $reset = [$name];
        }
    }

    $store = CircuitBreaker::sharedStore();
    echo 'Store: ', $store instanceof FileCircuitBreakerStore
        ? 'file (' . (trim((string) getenv('CIRCUIT_BREAKER_DIR')) ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcare-circuit') . ')'
        : 'memory (per process - nothing to show)', PHP_EOL;

    $anyOpen = false;
    foreach (CircuitBreaker::SERVICES as $name) {
        $breaker = CircuitBreaker::for($name);
        if ($reset !== null && in_array($name, $reset, true)) {
            $breaker->reset();
        }
        $s = $breaker->snapshot();
        $anyOpen = $anyOpen || $s['state'] !== CircuitState::Closed->value;
        printf(
            "  %-9s %-9s failures=%d retry_after=%ds  (threshold %d in %ds, open %ds%s)%s",
            $s['name'],
            strtoupper($s['state']),
            $s['failures'],
            $s['retry_after_s'],
            $s['failure_threshold'],
            $s['window_seconds'],
            $s['open_seconds'],
            $s['enabled'] ? '' : ', DISABLED',
            PHP_EOL
        );
    }

    exit($anyOpen ? 1 : 0);
}
