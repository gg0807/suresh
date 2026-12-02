<?php

declare(strict_types=1);

/**
 * MedCare CRM - RabbitMQ consumer (PHP 8.3 CLI).
 *
 * Consumes the events published by BillingManager and PatientManager and writes one audit_logs row per event:
 *     billing.payment.recorded  -> action "payment.recorded", entity invoice
 *     patient.created           -> action "patient.created",  entity patient
 *
 *     composer queue:work                 (or: php bin/queue_worker.php, from migrated/)
 *     docker compose up -d queue-worker   (runs it as a service)
 *
 * Guarantees
 *  - At-least-once: a message is acked only after its row is written. Redelivered messages are skipped by
 *    message id ("t:0:queue:processed:<id>" in Redis, 7 days). Without Redis a redelivery can write a
 *    duplicate audit row - never a lost one.
 *  - A malformed message or failing handler is rejected to medcare.events.dead (no requeue loop).
 *  - Tenant isolation: every row is written with the tenant_id carried by the event.
 *  - No PII: events hold ids, amounts and statuses only (enforced by MessageQueue::publish()), and this
 *    script prints only event names, message ids and entity ids.
 *  - SIGTERM / SIGINT (Docker stop, Ctrl+C) finish the current message and exit cleanly when pcntl exists.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/rabbitmq.php';
require_once __DIR__ . '/../config/redis.php';
require_once __DIR__ . '/../database/ConnectionFactory.php';

const PROCESSED_TTL = 7 * 24 * 3600;

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, static function () use (&$stop): void {
            $stop = true;
        });
    }
}

$log = static function (string $message): void {
    fwrite(STDOUT, sprintf('[%s] %s%s', date('Y-m-d H:i:s'), $message, PHP_EOL));
};

/**
 * Lazily (re)connected PDO: a worker that idles past MariaDB's wait_timeout gets "server has gone away",
 * so the connection is pinged before each message and reopened when it is dead.
 */
$pdo = null;
$db = static function () use (&$pdo): PDO {
    if ($pdo instanceof PDO) {
        try {
            $pdo->query('SELECT 1');

            return $pdo;
        } catch (PDOException) {
            $pdo = null;
        }
    }

    return $pdo = ConnectionFactory::fromEnvironment()->create(); // RuntimeException with a redacted message
};

/** Positive integer field of the event data, or an exception (-> dead-letter queue). */
$id = static function (array $data, string $key): int {
    $value = $data[$key] ?? null;
    if (!is_int($value) || $value <= 0) {
        throw new UnexpectedValueException(sprintf('Event field "%s" must be a positive integer.', $key));
    }

    return $value;
};

/**
 * event name => fn(data): audit row [tenant_id, user_id, action, entity_type, entity_id, details JSON]
 *
 * @var array<string, callable(array<string, mixed>): array{int, ?int, string, string, int, ?string}> $handlers
 */
$handlers = [
    'billing.payment.recorded' => static fn (array $data): array => [
        $id($data, 'tenant_id'),
        $id($data, 'recorded_by'),
        'payment.recorded',
        'invoice',
        $id($data, 'invoice_id'),
        json_encode([
            'payment_id'     => $id($data, 'payment_id'),
            'reference_no'   => (string) ($data['reference_no'] ?? ''),
            'amount'         => (string) ($data['amount'] ?? ''),
            'payment_method' => (string) ($data['payment_method'] ?? ''),
            'invoice_status' => (string) ($data['invoice_status'] ?? ''),
        ], JSON_THROW_ON_ERROR),
    ],
    'patient.created' => static fn (array $data): array => [
        $id($data, 'tenant_id'),
        null,
        'patient.created',
        'patient',
        $id($data, 'patient_id'),
        null,
    ],
];

$cache = redis_cache();
// No circuit breaker for the worker: if RabbitMQ is down it exits 1 and Docker's restart policy retries.
$queue = MessageQueue::fromEnvironment(heartbeat: 30, circuitBreaker: false);

$log(sprintf(
    'Worker started: queues %s, Redis dedupe %s. Waiting for messages...',
    implode(', ', array_keys(MessageQueue::QUEUES)),
    $cache->isAvailable() ? 'on' : 'OFF (duplicates possible on redelivery)'
));

try {
    $queue->consume(
        static function (array $envelope) use ($handlers, $cache, $db, $log): void {
            $event = $envelope['event'];
            if (!isset($handlers[$event])) {
                throw new UnexpectedValueException(sprintf('No handler for event "%s".', $event));
            }

            // Global (not tenant) key: tenantKey() requires an id > 0, so 0 is spelled out here.
            $processedKey = 't:0:queue:processed:' . $envelope['id'];
            if ($cache->get($processedKey) !== null) {
                $log(sprintf('skip %s %s (already processed)', $event, $envelope['id']));

                return;
            }

            [$tenantId, $userId, $action, $entityType, $entityId, $details] = $handlers[$event]($envelope['data']);

            $db()->prepare(
                'INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id, details)'
                . ' VALUES (:tenant_id, :user_id, :action, :entity_type, :entity_id, :details)'
            )->execute([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'action'      => $action,
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'details'     => $details,
            ]);

            $cache->set($processedKey, 1, PROCESSED_TTL);
            $log(sprintf('done %s %s tenant=%d %s=%d', $event, $envelope['id'], $tenantId, $entityType, $entityId));
        },
        // By reference: an arrow fn would capture $stop's value (false) once and never see the signal.
        static function () use (&$stop): bool {
            return $stop;
        },
    );
} catch (Throwable $e) {
    $log('Worker stopped with an error: ' . db_redact($e->getMessage()));
    exit(1);
}

$queue->close();
$log('Worker stopped.');
exit(0);
