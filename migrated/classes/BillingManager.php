<?php

declare(strict_types=1);

/**
 * BillingManager (PHP 8.3, PDO, MariaDB 12 / MySQL 8, Redis cache, RabbitMQ events)
 *
 * PHP 8 upgrade of the legacy PHP 5.6 class:
 *  - __construct() replaces the PHP 4-style constructor (ignored since PHP 8.0, so tenant_id was never set
 *    and every query ran with "tenant_id = " followed by nothing).
 *  - Typed, readonly properties replace `var`.
 *  - create_function() (removed in PHP 8.0) is gone: invoices are ordered by total_due DESC in SQL.
 *  - mysql_num_rows() / mysql_fetch_assoc() (removed in PHP 7.0) replaced by PDO.
 *  - count(null) (TypeError in PHP 8.0) in countBillableItems() returns 0, as on PHP 5.6.
 *  - PDO prepared statements replace string-built SQL and db_escape() (CLAUDE.md rule 3).
 *
 * MED-103 fixes (Expected Behaviour 1-3 of the ticket; item 4, the GST-before/after-insurance question in
 * calculate_invoice_total(), is still waiting for Finance and is NOT touched here):
 *  1. INSERT payments + UPDATE invoices run in ONE transaction; the invoice row is locked (FOR UPDATE)
 *     so two concurrent payments cannot both read the same amount_paid. A deadlock (the 15 Oct 2026
 *     incident) is retried up to MAX_ATTEMPTS times; any other failure rolls back and nothing is saved.
 *  2. Amounts <= 0, sub-cent amounts and amounts above the remaining balance (total_due - amount_paid)
 *     are rejected. Money is compared in integer cents, never in floats.
 *  3. The card number is never logged, stored, cached or queued (#[\SensitiveParameter] also keeps it out
 *     of stack traces). PCI DSS.
 *
 * Multi-tenant isolation (CLAUDE.md rule 1): every query is bound to the constructor's tenant id, and the
 * invoice -> patient join also requires p.tenant_id = i.tenant_id.
 *
 * Cache and events (config/redis.php, config/rabbitmq.php):
 *  - listInvoices() is cached per tenant + status for INVOICE_CACHE_TTL seconds; recordPayment()
 *    invalidates the tenant's invoice namespace after commit. Bypassed inside a transaction.
 *  - recordPayment() publishes "billing.payment.recorded" (ids, amount, status - no card or patient data)
 *    after commit. bin/queue_worker.php consumes it.
 *  - Both are fail-open: with Redis / RabbitMQ down or not installed, billing works exactly the same.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../includes/helpers.php';

class BillingManager
{
    /** invoices.status ENUM values. */
    private const array STATUSES = ['unpaid', 'partial', 'paid', 'void'];

    /** Seconds an invoice list stays in Redis (contains patient names and MRNs, so kept short). */
    private const int INVOICE_CACHE_TTL = 30;

    /** Attempts for a payment transaction that hits a deadlock (MED-103 incident). */
    private const int MAX_ATTEMPTS = 3;

    /** DECIMAL(10,2): at most 8 digits before the point. */
    private const int MAX_AMOUNT_CENTS = 99_999_999_99;

    private readonly PDO $pdo;
    private readonly RedisCache $cache;
    private readonly MessageQueue $queue;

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
            throw new InvalidArgumentException('BillingManager requires a valid tenant id.');
        }

        $this->pdo   = $pdo ?? db_connect();
        $this->cache = $cache ?? redis_cache();
        $this->queue = $queue ?? message_queue();
    }

    public function getTenantId(): int
    {
        return $this->tenantId;
    }

    /**
     * Invoices of the current tenant with the patient's name and MRN, highest total_due first.
     *
     * $status comes straight from $_GET in public/billing.php, so it is not typed as ?string: a crafted
     * "status[]=x" must not turn into a TypeError page. null / '' / non-string = all statuses; an unknown
     * status matches nothing (same result as the legacy query, without the round trip).
     *
     * @return list<array<string, mixed>>
     */
    public function listInvoices(mixed $status = null): array
    {
        $status = is_string($status) ? trim($status) : '';

        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            return [];
        }

        $sql = 'SELECT i.*, p.first_name, p.last_name, p.mrn'
             . ' FROM invoices i'
             . ' JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id'
             . ' WHERE i.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($status !== '') {
            $sql .= ' AND i.status = :status';
            $params['status'] = $status;
        }

        // Replaces the legacy usort(create_function(...)) on total_due DESC; i.id makes ties deterministic.
        $sql .= ' ORDER BY i.total_due DESC, i.id ASC';

        $cacheKey = $this->invoiceCacheKey($status === '' ? 'all' : $status);
        if ($cacheKey !== null) {
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Legacy behaviour: a failed query showed an empty list rather than a fatal error.
            $this->logDbError(__METHOD__, $e);

            return [];
        }

        if ($cacheKey !== null) {
            $this->cache->set($cacheKey, $invoices, self::INVOICE_CACHE_TTL);
        }

        return $invoices;
    }

    /**
     * Record a patient payment against an invoice of the current tenant (MED-103).
     *
     * Parameters are untyped because public/billing.php passes raw $_POST values; each one is validated here
     * and a bad value returns ['error' => ...] instead of a TypeError.
     *
     * @param mixed $cardNumber Accepted for backwards compatibility only. Never logged, stored, cached or queued.
     * @return array{reference_no: string, payment_id: int, new_paid: float, status: string}|array{error: string}
     */
    public function recordPayment(
        mixed $invoiceId,
        mixed $amount,
        mixed $paymentMethod,
        mixed $recordedBy,
        #[\SensitiveParameter] mixed $cardNumber = '',
    ): array {
        unset($cardNumber); // PCI DSS (MED-103 #3): dropped immediately.

        $invoiceId = self::positiveInt($invoiceId);
        if ($invoiceId === null) {
            return ['error' => 'Invoice not found'];
        }

        $userId = self::positiveInt($recordedBy);
        if ($userId === null) {
            return ['error' => 'A signed-in user is required to record a payment'];
        }

        $amountCents = self::amountInputToCents($amount);
        if ($amountCents === null) {
            return ['error' => 'Invalid payment amount'];
        }
        if ($amountCents <= 0) {
            return ['error' => 'Payment amount must be greater than zero'];
        }

        $method = is_scalar($paymentMethod) ? trim((string) $paymentMethod) : '';
        if (preg_match('/^[A-Za-z0-9 _-]{1,32}$/D', $method) !== 1) {
            return ['error' => 'Invalid payment method'];
        }

        // When a caller already opened a transaction, run inside it and leave commit, retry and publishing
        // to that caller: committing or rolling back someone else's transaction would break their unit of work.
        $ownsTransaction = !$this->pdo->inTransaction();

        for ($attempt = 1; ; $attempt++) {
            try {
                if ($ownsTransaction) {
                    $this->pdo->beginTransaction();
                }

                $result = $this->applyPayment($invoiceId, $amountCents, $method, $userId);

                if (isset($result['error'])) {
                    // Validation failed before any write.
                    if ($ownsTransaction) {
                        $this->pdo->rollBack();
                    }

                    return $result;
                }

                if ($ownsTransaction) {
                    $this->pdo->commit();
                }
                break;
            } catch (PDOException $e) {
                if (!$ownsTransaction) {
                    // The caller's transaction may now hold a half-applied payment: let the caller roll it back
                    // instead of returning an error it might ignore and commit.
                    throw $e;
                }
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                if ($attempt < self::MAX_ATTEMPTS && self::isDeadlock($e)) {
                    usleep(random_int(20_000, 100_000) * $attempt); // jittered back-off before retrying
                    continue;
                }

                $this->logDbError(__METHOD__, $e);

                return ['error' => 'Payment could not be recorded; no changes were saved'];
            }
        }

        // ---- committed (or part of the caller's still-open transaction) ----

        $this->cache->invalidateNamespace($this->invoiceNamespace());

        // MED-103 #3: identifiers and amounts only - the legacy 'card_input' field is gone.
        log_crm_event('info', 'Payment recorded', [
            'tenant_id'    => $this->tenantId,
            'invoice_id'   => $invoiceId,
            'payment_id'   => $result['payment_id'],
            'reference_no' => $result['reference_no'],
            'amount'       => self::centsToDecimal($amountCents),
            'method'       => $method,
            'status'       => $result['status'],
        ]);

        if ($ownsTransaction) {
            $this->queue->publish('billing.payment.recorded', [
                'tenant_id'      => $this->tenantId,
                'invoice_id'     => $invoiceId,
                'payment_id'     => $result['payment_id'],
                'reference_no'   => $result['reference_no'],
                'amount'         => self::centsToDecimal($amountCents),
                'payment_method' => $method,
                'invoice_status' => $result['status'],
                'recorded_by'    => $userId,
            ]);
        }

        return $result;
    }

    /**
     * Count line items. PHP 5.6 returned 0 for count(null); PHP 8 throws a TypeError.
     *
     * @param Countable|array<mixed>|null $items
     */
    public function countBillableItems(Countable|array|null $items = null): int
    {
        return $items === null ? 0 : count($items);
    }

    // -----------------------------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------------------------

    /**
     * Runs inside the payment transaction: lock, validate, insert, update.
     * Returns ['error' => ...] before any write when the payment is not allowed.
     *
     * @return array{reference_no: string, payment_id: int, new_paid: float, status: string}|array{error: string}
     * @throws PDOException
     */
    private function applyPayment(int $invoiceId, int $amountCents, string $method, int $userId): array
    {
        // FOR UPDATE: a concurrent payment on the same invoice waits here instead of reading a stale amount_paid.
        $stmt = $this->pdo->prepare(
            'SELECT id, total_due, amount_paid, status FROM invoices'
            . ' WHERE id = :id AND tenant_id = :tenant_id LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['id' => $invoiceId, 'tenant_id' => $this->tenantId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($invoice === false) {
            return ['error' => 'Invoice not found'];
        }
        if ($invoice['status'] === 'void') {
            return ['error' => 'Invoice is void'];
        }

        $dueCents     = self::decimalToCents($invoice['total_due']);
        $paidCents    = self::decimalToCents($invoice['amount_paid']);
        $balanceCents = $dueCents - $paidCents;

        if ($balanceCents <= 0) {
            return ['error' => 'Invoice has no outstanding balance'];
        }
        if ($amountCents > $balanceCents) {
            return ['error' => 'Payment exceeds the remaining balance of ' . self::centsToDecimal($balanceCents)];
        }

        $reference = 'PAY-' . date('YmdHis') . '-' . random_int(100, 999);

        $insert = $this->pdo->prepare(
            'INSERT INTO payments (tenant_id, invoice_id, amount, payment_method, reference_no, recorded_by)'
            . ' VALUES (:tenant_id, :invoice_id, :amount, :payment_method, :reference_no, :recorded_by)'
        );
        $insert->execute([
            'tenant_id'      => $this->tenantId,
            'invoice_id'     => $invoiceId,
            'amount'         => self::centsToDecimal($amountCents), // exact DECIMAL string, no float rounding
            'payment_method' => $method,
            'reference_no'   => $reference,
            'recorded_by'    => $userId,
        ]);
        $paymentId = (int) $this->pdo->lastInsertId();

        $newPaidCents = $paidCents + $amountCents;
        $newStatus    = $newPaidCents >= $dueCents ? 'paid' : 'partial';

        $update = $this->pdo->prepare(
            'UPDATE invoices SET amount_paid = :amount_paid, status = :status,'
            . ' paid_at = IF(:is_paid = 1, NOW(), NULL)'
            . ' WHERE id = :id AND tenant_id = :tenant_id'
        );
        $update->execute([
            'amount_paid' => self::centsToDecimal($newPaidCents),
            'status'      => $newStatus,
            'is_paid'     => $newStatus === 'paid' ? 1 : 0,
            'id'          => $invoiceId,
            'tenant_id'   => $this->tenantId,
        ]);

        return [
            'reference_no' => $reference,
            'payment_id'   => $paymentId,
            'new_paid'     => $newPaidCents / 100,
            'status'       => $newStatus,
        ];
    }

    /** Redis namespace holding this tenant's cached invoice lists. */
    private function invoiceNamespace(): string
    {
        return RedisCache::tenantKey($this->tenantId, 'invoices', 'list');
    }

    /**
     * Versioned, tenant-scoped key, or null when the result must not be cached
     * (Redis unavailable, or inside a transaction whose rows may be rolled back).
     */
    private function invoiceCacheKey(string $statusKey): ?string
    {
        if ($this->pdo->inTransaction()) {
            return null;
        }

        $namespace = $this->invoiceNamespace();
        $version   = $this->cache->namespaceVersion($namespace);
        if ($version === null) {
            return null;
        }

        return sprintf('%s:v%d:%s', $namespace, $version, $statusKey);
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\s*[1-9][0-9]{0,9}\s*$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * User-entered amount -> cents. Accepts "50", "50.5", "50.50", "-50", 50, 50.5; negatives are parsed so
     * the caller can say "must be greater than zero". Returns null for exponents ("1e3"), text, sub-cent
     * values ("50.555") and anything above DECIMAL(10,2).
     */
    private static function amountInputToCents(mixed $amount): ?int
    {
        if (is_int($amount)) {
            $cents = $amount * 100;
        } elseif (is_float($amount) && is_finite($amount)) {
            $cents = (int) round($amount * 100);
            if (abs($cents - $amount * 100) > 0.000001) {
                return null; // more than 2 decimal places
            }
        } elseif (is_string($amount) && preg_match('/^\s*(-?)(\d{1,8})(?:\.(\d{1,2}))?\s*$/D', $amount, $m) === 1) {
            $cents = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
            if ($m[1] === '-') {
                $cents = -$cents;
            }
        } else {
            return null;
        }

        return $cents > self::MAX_AMOUNT_CENTS ? null : $cents;
    }

    /** DECIMAL(10,2) column value ("109.00", "-45.50") -> cents. */
    private static function decimalToCents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private static function centsToDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }

    /** MySQL / MariaDB deadlock: SQLSTATE 40001, driver error 1213. */
    private static function isDeadlock(PDOException $e): bool
    {
        return $e->getCode() === '40001' || (int) ($e->errorInfo[1] ?? 0) === 1213;
    }

    /**
     * Logs a DB failure without patient or card data (quoted literals in the driver message are masked).
     */
    private function logDbError(string $method, PDOException $e): void
    {
        error_log(sprintf('[DB ERROR] %s SQLSTATE[%s] %s', $method, (string) $e->getCode(), db_redact($e->getMessage())));
    }
}
