<?php

declare(strict_types=1);

/**
 * PatientManager (PHP 8.x, PDO, MariaDB 12 / MySQL 8)
 *
 * PHP 8 upgrade of the legacy PHP 5.6 class:
 *  - __construct() replaces the PHP 4-style constructor (ignored since PHP 8.0, so tenant_id was never set).
 *  - Declared, typed properties replace `var` and the dynamic $this->last_query (deprecated in PHP 8.2).
 *  - foreach replaces each() (removed in PHP 8.0).
 *  - PDO prepared statements replace string-built SQL, db_escape() and mysql_num_rows()/mysql_fetch_assoc().
 *  - Typed class constants (PHP 8.3, matches composer.json "php": "^8.3").
 *  - createPatient() ignores non-scalar input (array injection) instead of storing "Array".
 *
 * Bugs fixed:
 *  - MED-101 #1: keyword OR conditions are parenthesised, so every match stays inside tenant_id.
 *  - MED-101 #2: status filter uses strict comparison; '' and '0' mean "all statuses" on every PHP version.
 *  - PII: createPatient() no longer logs the raw payload (national_id, address, ...). CLAUDE.md rule 2.
 *  - Strict-mode safety: empty dob is stored as NULL instead of '0000-00-00'; dob and gender are validated
 *    instead of being silently coerced by MySQL.
 *
 * Cache and events (config/redis.php, config/rabbitmq.php):
 *  - searchPatients() is cached in Redis per tenant ("t:{tenant}:patients:search"), keyed by a SHA-256 of the
 *    keyword + status (raw search text never reaches Redis), for SEARCH_CACHE_TTL seconds. createPatient()
 *    invalidates the tenant's search namespace. The cache is bypassed while the connection is inside a
 *    transaction, so uncommitted rows (e.g. test fixtures that are rolled back) are never cached.
 *  - getPatientById() is NOT cached: it returns SELECT * including national_id, which must not be copied
 *    into another data store (CLAUDE.md rule 2).
 *  - createPatient() publishes "patient.created" {tenant_id, patient_id} after the insert is committed.
 *  - Both are fail-open: with Redis / RabbitMQ down or not installed the class behaves exactly as before.
 *
 * Business rules preserved: same columns, same ordering, same full_name field, same keyword matching
 * (first/last name LIKE, exact MRN), same error messages and return shapes.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../includes/helpers.php';

class PatientManager
{
    /** Status values that legacy callers/bookmarks use to mean "all statuses" (MED-101). */
    private const array ALL_STATUSES = ['', '0'];

    /** patients.gender ENUM values. */
    private const array GENDERS = ['M', 'F', 'O'];

    /**
     * Seconds a search result stays in Redis. Short on purpose: rows contain contact details (phone, email,
     * dob), and a write made outside createPatient() becomes visible after at most this long.
     */
    private const int SEARCH_CACHE_TTL = 60;

    private readonly PDO $pdo;
    private readonly RedisCache $cache;
    private readonly MessageQueue $queue;

    /** Last SQL built by searchPatients() - placeholders only, never contains patient data. */
    private ?string $lastQuery = null;

    /**
     * @param int               $tenantId Authenticated clinic's tenant id (must be > 0).
     * @param PDO|null          $pdo      Optional connection (tests inject one); defaults to db_connect().
     * @param RedisCache|null   $cache    Optional cache; defaults to redis_cache(). RedisCache::disabled() turns it off.
     * @param MessageQueue|null $queue    Optional publisher; defaults to message_queue(). MessageQueue::disabled() turns it off.
     */
    public function __construct(
        private readonly int $tenantId,
        ?PDO $pdo = null,
        ?RedisCache $cache = null,
        ?MessageQueue $queue = null,
    ) {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('PatientManager requires a valid tenant id.');
        }

        $this->pdo   = $pdo ?? db_connect();
        $this->cache = $cache ?? redis_cache();
        $this->queue = $queue ?? message_queue();
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    public function getLastQuery(): ?string
    {
        return $this->lastQuery;
    }

    /**
     * Search the current tenant's patients by keyword (first/last name contains, or exact MRN)
     * and optional status. '' / '0' / null status = all statuses.
     *
     * Nullable parameters: callers in non-strict files may still pass a missing $_GET key (null);
     * null is treated as ''. public/patients.php normalises both values to strings first.
     *
     * @return list<array<string, mixed>> Rows with an added 'full_name' key.
     */
    public function searchPatients(?string $keyword = '', ?string $status = ''): array
    {
        $keyword = $keyword ?? '';
        $status  = $status ?? '';

        $sql = 'SELECT id, tenant_id, mrn, first_name, last_name, dob, gender, phone, email, insurance_provider, status'
             . ' FROM patients WHERE tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($keyword !== '') {
            // MED-101 FIX #1: parentheses keep tenant scoping on every OR branch.
            // Separate placeholders because native prepares cannot reuse a named parameter.
            $sql .= ' AND (first_name LIKE :kw_first OR last_name LIKE :kw_last OR mrn = :kw_mrn)';
            $params['kw_first'] = '%' . $keyword . '%';
            $params['kw_last']  = '%' . $keyword . '%';
            $params['kw_mrn']   = $keyword;
        }

        // MED-101 FIX #2: strict comparison, identical on PHP 5.6 and 8.x ('pending' is never treated as 0).
        if (in_array($status, self::ALL_STATUSES, true)) {
            $status = ''; // '' and '0' share one cache entry
        } else {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        $sql .= ' ORDER BY last_name ASC, first_name ASC';
        $this->lastQuery = $sql;

        $cacheKey = $this->searchCacheKey($keyword, $status);
        if ($cacheKey !== null) {
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Legacy behaviour: a failed query showed an empty list rather than a fatal error.
            $this->logDbError(__METHOD__, $e);

            return [];
        }

        $patients = [];
        foreach ($rows as $patient) {
            $patient['full_name'] = $patient['first_name'] . ' ' . $patient['last_name'];
            $patients[] = $patient;
        }

        // Only successful queries are cached; a DB error above returned [] without caching it.
        if ($cacheKey !== null) {
            $this->cache->set($cacheKey, $patients, self::SEARCH_CACHE_TTL);
        }

        return $patients;
    }

    /**
     * @return array<string, mixed>|null Full patient row for the current tenant, or null if not found.
     */
    public function getPatientById(int $patient_id): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM patients WHERE id = :id AND tenant_id = :tenant_id LIMIT 1'
            );
            $stmt->execute(['id' => $patient_id, 'tenant_id' => $this->tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->logDbError(__METHOD__, $e);

            return null;
        }

        return $row === false ? null : $row;
    }

    /**
     * Create a patient for the current tenant.
     *
     * @param array<string, mixed> $data Typically $_POST.
     * @return array{id: int}|array{error: string}
     */
    public function createPatient(array $data): array
    {
        // Missing keys and array injection (mrn[]=x) become ''; (string) on an array would raise
        // "Array to string conversion" and store the literal text "Array".
        $field = static fn (string $key): string => is_scalar($data[$key] ?? null)
            ? sanitize_input($data[$key])
            : '';

        $mrn        = $field('mrn');
        $first_name = $field('first_name');
        $last_name  = $field('last_name');
        $dob_input  = $field('dob');
        $gender     = strtoupper($field('gender'));
        $national_id = $field('national_id');
        $phone      = $field('phone');
        $email      = $field('email');
        $address    = $field('address');
        $insurance  = $field('insurance_provider');
        $policy_no  = $field('insurance_policy_no');

        // Same checks and messages as legacy (now validated on the raw value, not the SQL-escaped one).
        if ($email !== '' && !validate_email_legacy($email)) {
            return ['error' => 'Invalid email format'];
        }
        if ($phone !== '' && !validate_phone_legacy($phone)) {
            return ['error' => 'Invalid phone format'];
        }

        // Legacy wrote '0000-00-00' for a missing dob (rejected by strict MariaDB; schema default is NULL).
        $dob = null;
        if ($dob_input !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dob_input);
            if ($parsed === false || $parsed->format('Y-m-d') !== $dob_input) {
                return ['error' => 'Invalid date of birth'];
            }
            $dob = $dob_input;
        }

        // Legacy inserted any value into the ENUM; empty now uses the schema default 'O'.
        if ($gender === '') {
            $gender = 'O';
        } elseif (!in_array($gender, self::GENDERS, true)) {
            return ['error' => 'Invalid gender'];
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO patients'
                . ' (tenant_id, mrn, first_name, last_name, dob, gender, national_id, phone, email, address,'
                . ' insurance_provider, insurance_policy_no, status)'
                . ' VALUES (:tenant_id, :mrn, :first_name, :last_name, :dob, :gender, :national_id, :phone, :email,'
                . ' :address, :insurance_provider, :insurance_policy_no, :status)'
            );
            $stmt->execute([
                'tenant_id'           => $this->tenantId,
                'mrn'                 => $mrn,
                'first_name'          => $first_name,
                'last_name'           => $last_name,
                'dob'                 => $dob,
                'gender'              => $gender,
                'national_id'         => $national_id,
                'phone'               => $phone,
                'email'               => $email,
                'address'             => $address,
                'insurance_provider'  => $insurance,
                'insurance_policy_no' => $policy_no,
                'status'              => 'active',
            ]);
        } catch (PDOException $e) {
            $this->logDbError(__METHOD__, $e);

            return ['error' => 'Failed to create patient'];
        }

        $new_id = (int) $this->pdo->lastInsertId();

        // Cached searches of this tenant no longer include the new patient.
        $this->cache->invalidateNamespace($this->searchNamespace());

        // PII FIX: legacy logged the full $data payload (national_id, address, ...). Identifiers only.
        log_crm_event('info', 'Patient created', ['patient_id' => $new_id, 'tenant_id' => $this->tenantId]);

        // Publish only once the row is committed. Inside a caller's transaction the insert may still be
        // rolled back, so that caller publishes after its own commit.
        if (!$this->pdo->inTransaction()) {
            $this->queue->publish('patient.created', [
                'tenant_id'  => $this->tenantId,
                'patient_id' => $new_id,
            ]);
        }

        return ['id' => $new_id];
    }

    /** Redis namespace holding this tenant's cached searches. */
    private function searchNamespace(): string
    {
        return RedisCache::tenantKey($this->tenantId, 'patients', 'search');
    }

    /**
     * Versioned, tenant-scoped key for one search, or null when the result must not be cached
     * (Redis unavailable, or inside a transaction whose rows may be rolled back).
     */
    private function searchCacheKey(string $keyword, string $status): ?string
    {
        if ($this->pdo->inTransaction()) {
            return null;
        }

        $namespace = $this->searchNamespace();
        $version   = $this->cache->namespaceVersion($namespace);
        if ($version === null) {
            return null;
        }

        return sprintf('%s:v%d:%s', $namespace, $version, RedisCache::hashKeyPart($keyword, $status));
    }

    /**
     * Logs a DB failure without patient data (quoted literals in the driver message are masked).
     */
    private function logDbError(string $method, PDOException $e): void
    {
        error_log(sprintf('[DB ERROR] %s SQLSTATE[%s] %s', $method, (string) $e->getCode(), db_redact($e->getMessage())));
    }
}
