<?php

declare(strict_types=1);

/**
 * MedCare CRM - Redis cache (PHP 8.3, predis/predis).
 *
 * Settings (migrated/.env or real environment variables, which always win):
 *     REDIS_ENABLED   true|false        default true
 *     REDIS_HOST      host name / IP    default 127.0.0.1   (Docker: redis)
 *     REDIS_PORT      1-65535           default 6379
 *     REDIS_USERNAME  ACL user          default empty (password-only AUTH)
 *     REDIS_PASSWORD  AUTH password     default empty
 *     REDIS_DATABASE  0-15              default 0
 *     REDIS_PREFIX    key prefix        default medcare:
 *     REDIS_TIMEOUT   seconds           default 1.0  (connect + read/write)
 *     REDIS_TLS       true|false        default false
 *
 * Design rules
 *  - FAIL-OPEN: the cache is an optimisation, never a dependency. If predis is not installed, Redis is down
 *    or a command fails, every call behaves like a cache miss and the app keeps reading from MariaDB.
 *    The first failure is logged once (no data, no password) and Redis is skipped for the rest of the request.
 *  - TENANT ISOLATION (CLAUDE.md rule 1): callers build keys with tenantKey(), so every cached value is
 *    namespaced by tenant_id; one clinic can never read another clinic's cache entry.
 *  - INVALIDATION by versioned namespace: readers put the namespace version in the key, writers call
 *    invalidateNamespace() (one INCR). No KEYS/SCAN, and a reader racing a writer can only cache under the
 *    old version, which nobody reads any more.
 *  - PII (CLAUDE.md rule 2): values are JSON (never unserialize()), keys never contain raw user input
 *    (hash it, see hashKeyPart()), and nothing is logged except the operation name and the driver message.
 *    Never cache national_id or card data; keep TTLs short for rows that contain contact details.
 *  - CIRCUIT BREAKER (config/CircuitBreaker.php, "redis"): after repeated failures across requests, Redis is
 *    not even contacted until the cool-down ends, so a dead Redis costs no connect timeout per request.
 *
 * Usage:
 *     require_once __DIR__ . '/../config/redis.php';
 *     $cache = redis_cache();
 *     $rows  = $cache->get($key) ?? loadFromDb();
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

// predis/predis is installed by Composer; the legacy entry points do not load the autoloader themselves.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

final class RedisCache
{
    private const int DEFAULT_PORT = 6379;

    private ?\Predis\ClientInterface $client = null;

    /** Set after the first failure: Redis is not retried during this request / process. */
    private bool $unavailable = false;

    public function __construct(
        private readonly bool $enabled,
        private readonly string $host = '127.0.0.1',
        private readonly int $port = self::DEFAULT_PORT,
        private readonly string $username = '',
        #[\SensitiveParameter] private readonly string $password = '',
        private readonly int $database = 0,
        private readonly string $prefix = 'medcare:',
        private readonly float $timeout = 1.0,
        private readonly bool $tls = false,
        private readonly ?CircuitBreaker $breaker = null,
    ) {
        if (preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])$/D', $host) !== 1) {
            throw new InvalidArgumentException('REDIS_HOST is not a valid host name / IP address.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('REDIS_PORT must be between 1 and 65535.');
        }
        if ($database < 0 || $database > 15) {
            throw new InvalidArgumentException('REDIS_DATABASE must be between 0 and 15.');
        }
        if (preg_match('/^[A-Za-z0-9:_.-]{0,64}$/D', $prefix) !== 1) {
            throw new InvalidArgumentException('REDIS_PREFIX may only contain letters, digits, ":", "_", "." and "-".');
        }
        if ($timeout <= 0) {
            throw new InvalidArgumentException('REDIS_TIMEOUT must be greater than 0.');
        }
    }

    public static function fromEnvironment(): self
    {
        $env = static fn (string $key, string $default = ''): string => ($value = getenv($key)) === false || $value === ''
            ? $default
            : trim($value);

        return new self(
            enabled:  filter_var($env('REDIS_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN),
            host:     $env('REDIS_HOST', '127.0.0.1'),
            port:     (int) $env('REDIS_PORT', (string) self::DEFAULT_PORT),
            username: $env('REDIS_USERNAME'),
            password: (string) getenv('REDIS_PASSWORD'),
            database: (int) $env('REDIS_DATABASE', '0'),
            prefix:   $env('REDIS_PREFIX', 'medcare:'),
            timeout:  (float) $env('REDIS_TIMEOUT', '1.0'),
            tls:      filter_var($env('REDIS_TLS', 'false'), FILTER_VALIDATE_BOOLEAN),
            breaker:  CircuitBreaker::for(CircuitBreaker::REDIS),
        );
    }

    /** A cache that never stores anything (tests, misconfiguration, REDIS_ENABLED=false). */
    public static function disabled(): self
    {
        return new self(enabled: false);
    }

    // -----------------------------------------------------------------------------------------
    // Key helpers
    // -----------------------------------------------------------------------------------------

    /**
     * Tenant-scoped key: tenantKey(15, 'patients', 'search') -> "t:15:patients:search".
     */
    public static function tenantKey(int $tenantId, string ...$parts): string
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Cache keys require a valid tenant id.');
        }
        foreach ($parts as $part) {
            if (preg_match('/^[A-Za-z0-9_.-]+$/D', $part) !== 1) {
                throw new InvalidArgumentException('Cache key parts must be plain identifiers; hash user input with hashKeyPart().');
            }
        }

        return 't:' . $tenantId . ($parts === [] ? '' : ':' . implode(':', $parts));
    }

    /** Turns user input (search keywords, filters) into a key part that reveals nothing in Redis. */
    public static function hashKeyPart(string ...$values): string
    {
        return hash('sha256', implode("\0", $values));
    }

    // -----------------------------------------------------------------------------------------
    // Cache operations - none of them throw; failures behave like a miss
    // -----------------------------------------------------------------------------------------

    public function isAvailable(): bool
    {
        return $this->client() !== null;
    }

    /**
     * @return mixed Decoded value, or null on a miss / when Redis is unavailable.
     */
    public function get(string $key): mixed
    {
        $client = $this->client();
        if ($client === null) {
            return null;
        }

        try {
            $raw = $client->get($key);
        } catch (\Predis\PredisException $e) {
            $this->fail('GET', $e);
            return null;
        }

        if ($raw === null) {
            return null;
        }

        try {
            return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->delete($key); // corrupt entry: drop it and treat as a miss

            return null;
        }
    }

    /**
     * Stores a JSON-encodable value. null cannot be cached (it is indistinguishable from a miss).
     */
    public function set(string $key, mixed $value, int $ttlSeconds): bool
    {
        if ($value === null || $ttlSeconds <= 0) {
            return false;
        }
        $client = $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $client->set($key, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'EX', $ttlSeconds);

            return true;
        } catch (JsonException) {
            return false;
        } catch (\Predis\PredisException $e) {
            $this->fail('SET', $e);

            return false;
        }
    }

    public function delete(string ...$keys): bool
    {
        $client = $keys === [] ? null : $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $client->del($keys);

            return true;
        } catch (\Predis\PredisException $e) {
            $this->fail('DEL', $e);

            return false;
        }
    }

    /**
     * Read-through helper. The loader runs outside any try/catch here, so its own errors still surface.
     * A loader result of null is returned but not cached.
     *
     * @template T
     * @param callable(): T $loader
     * @return T
     */
    public function remember(string $key, int $ttlSeconds, callable $loader): mixed
    {
        $cached = $this->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $value = $loader();
        $this->set($key, $value, $ttlSeconds);

        return $value;
    }

    /**
     * Current version of a namespace (0 if never invalidated).
     * Returns null when Redis is unavailable, so callers can skip caching entirely.
     */
    public function namespaceVersion(string $namespace): ?int
    {
        $client = $this->client();
        if ($client === null) {
            return null;
        }

        try {
            return (int) ($client->get($namespace . ':ver') ?? 0);
        } catch (\Predis\PredisException $e) {
            $this->fail('GET version', $e);

            return null;
        }
    }

    /**
     * Invalidates every entry stored under the namespace's current version (one INCR).
     * If Redis is down the old entries simply expire with their TTL.
     */
    public function invalidateNamespace(string $namespace): void
    {
        $client = $this->client();
        if ($client === null) {
            return;
        }

        try {
            $client->incr($namespace . ':ver');
        } catch (\Predis\PredisException $e) {
            $this->fail('INCR version', $e);
        }
    }

    /**
     * Keeps the password out of var_dump() / print_r() output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enabled'     => $this->enabled,
            'host'        => $this->host,
            'port'        => $this->port,
            'username'    => $this->username,
            'password'    => $this->password === '' ? '' : '[redacted]',
            'database'    => $this->database,
            'prefix'      => $this->prefix,
            'tls'         => $this->tls,
            'unavailable' => $this->unavailable,
        ];
    }

    // -----------------------------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------------------------

    private function client(): ?\Predis\ClientInterface
    {
        if ($this->client !== null) {
            return $this->client;
        }
        if (!$this->enabled || $this->unavailable) {
            return null;
        }
        if (!class_exists(\Predis\Client::class)) {
            $this->unavailable = true;
            error_log('[CACHE] predis/predis is not installed (run "composer install"); continuing without Redis.');

            return null;
        }
        if ($this->breaker !== null && !$this->breaker->allowRequest()) {
            $this->unavailable = true; // circuit open: behave as a cache miss, no connect attempt

            return null;
        }

        $parameters = [
            'scheme'             => $this->tls ? 'tls' : 'tcp',
            'host'               => $this->host,
            'port'               => $this->port,
            'database'           => $this->database,
            'timeout'            => $this->timeout,
            'read_write_timeout' => $this->timeout,
        ];
        if ($this->username !== '') {
            $parameters['username'] = $this->username;
        }
        if ($this->password !== '') {
            $parameters['password'] = $this->password;
        }

        try {
            $client = new \Predis\Client($parameters, ['prefix' => $this->prefix]);
            $client->connect(); // fail here (once) instead of on every command
        } catch (\Predis\PredisException $e) {
            $this->fail('connect', $e);

            return null;
        }

        $this->breaker?->recordSuccess();

        return $this->client = $client;
    }

    private function fail(string $operation, Throwable $e): void
    {
        $this->unavailable = true;
        $this->client = null;
        $this->breaker?->recordFailure();

        // Predis messages contain host/port and the Redis error text - never values or the password.
        error_log(sprintf('[CACHE] Redis %s failed, continuing without cache: %s', $operation, $e->getMessage()));
    }
}

/**
 * Shared cache for the current request (same pattern as db_connect()).
 * A misconfigured REDIS_* value is logged and disables the cache instead of breaking the page.
 */
function redis_cache(): RedisCache
{
    static $cache = null;

    if ($cache === null) {
        try {
            $cache = RedisCache::fromEnvironment();
        } catch (InvalidArgumentException $e) {
            error_log('[CACHE] Redis disabled, invalid configuration: ' . $e->getMessage());
            $cache = RedisCache::disabled();
        }
    }

    return $cache;
}
