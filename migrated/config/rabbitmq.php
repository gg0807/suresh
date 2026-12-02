<?php

declare(strict_types=1);

/**
 * MedCare CRM - RabbitMQ event queue (PHP 8.3, php-amqplib/php-amqplib).
 *
 * Settings (migrated/.env or real environment variables, which always win):
 *     RABBITMQ_ENABLED          true|false        default true
 *     RABBITMQ_HOST             host name / IP    default 127.0.0.1   (Docker: rabbitmq)
 *     RABBITMQ_PORT             1-65535           default 5672
 *     RABBITMQ_USER             AMQP user         required when enabled (never "guest" outside localhost)
 *     RABBITMQ_PASSWORD         AMQP password
 *     RABBITMQ_VHOST            virtual host      default /
 *     RABBITMQ_CONNECT_TIMEOUT  seconds           default 2.0
 *
 * Topology (declared idempotently by publisher and worker; all durable):
 *     exchange  medcare.events        (topic)
 *       queue   medcare.billing       <- billing.#
 *       queue   medcare.patients      <- patient.#
 *     exchange  medcare.events.dlx    (fanout)  <- messages a consumer rejected
 *       queue   medcare.events.dead
 *
 * Message envelope (JSON, persistent, publisher-confirmed):
 *     {"event": "billing.payment.recorded", "id": "<uuid v4>", "occurred_at": "<ISO 8601>", "data": {...}}
 *
 * Design rules
 *  - PUBLISH AFTER COMMIT: callers publish only once their DB transaction has committed, so a consumer never
 *    sees a payment / patient that was rolled back.
 *  - PII / PCI DSS (CLAUDE.md rule 2): event data carries identifiers, amounts and statuses only. publish()
 *    rejects payloads with PII or card keys (national_id, card_number, phone, email, names, ...) and
 *    non-scalar values, so a careless caller fails loudly in development instead of leaking data to a queue.
 *  - FAIL-SAFE: if the library is missing or the broker is down, publish() returns false and logs the event
 *    type and its ids (safe by the rule above) so it can be replayed. The business write is never undone.
 *  - At-least-once delivery: consumers must be idempotent (bin/queue_worker.php dedupes on the message id).
 *  - CIRCUIT BREAKER (config/CircuitBreaker.php, "rabbitmq"): after repeated failures across requests the
 *    publisher stops connecting until the cool-down ends; events are logged for replay meanwhile. The worker
 *    opts out (fromEnvironment(circuitBreaker: false)) and relies on Docker's restart policy instead.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

// php-amqplib is installed by Composer; the legacy entry points do not load the autoloader themselves.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

final class MessageQueue
{
    public const string EXCHANGE             = 'medcare.events';
    public const string DEAD_LETTER_EXCHANGE = 'medcare.events.dlx';
    public const string DEAD_LETTER_QUEUE    = 'medcare.events.dead';

    /** Work queues and their binding keys on EXCHANGE. */
    public const array QUEUES = [
        'medcare.billing'  => ['billing.#'],
        'medcare.patients' => ['patient.#'],
    ];

    /** Payload keys that must never be put on a queue (CLAUDE.md rule 2, docs/architecture.md). */
    private const array FORBIDDEN_KEYS = [
        'national_id', 'nric', 'card_number', 'card_input', 'card', 'cvv', 'cvc', 'pan', 'expiry',
        'dob', 'date_of_birth', 'phone', 'email', 'address', 'first_name', 'last_name', 'full_name',
        'notes', 'clinical_notes', 'password', 'password_hash', 'insurance_policy_no',
    ];

    private const int DEFAULT_PORT = 5672;

    /** Seconds to wait for the broker's publisher confirm. */
    private const float CONFIRM_TIMEOUT = 3.0;

    private ?AMQPStreamConnection $connection = null;
    private ?AMQPChannel $channel = null;
    private bool $unavailable = false;

    /** Set by the nack / return listeners while waiting for a confirm. */
    private bool $publishRejected = false;

    public function __construct(
        private readonly bool $enabled,
        private readonly string $host = '127.0.0.1',
        private readonly int $port = self::DEFAULT_PORT,
        private readonly string $user = '',
        #[\SensitiveParameter] private readonly string $password = '',
        private readonly string $vhost = '/',
        private readonly float $connectTimeout = 2.0,
        private readonly int $heartbeat = 0,
        private readonly ?CircuitBreaker $breaker = null,
    ) {
        if (!$enabled) {
            return;
        }
        if (preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])$/D', $host) !== 1) {
            throw new InvalidArgumentException('RABBITMQ_HOST is not a valid host name / IP address.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('RABBITMQ_PORT must be between 1 and 65535.');
        }
        if ($user === '') {
            throw new InvalidArgumentException('RABBITMQ_USER is required when RABBITMQ_ENABLED=true.');
        }
        if ($vhost === '' || strlen($vhost) > 255) {
            throw new InvalidArgumentException('RABBITMQ_VHOST is invalid.');
        }
        if ($connectTimeout <= 0 || $heartbeat < 0) {
            throw new InvalidArgumentException('RABBITMQ_CONNECT_TIMEOUT must be > 0 and the heartbeat >= 0.');
        }
    }

    /**
     * @param int  $heartbeat      0 for short web requests; long-running consumers pass e.g. 30.
     * @param bool $circuitBreaker Guard connects with the shared "rabbitmq" breaker (web requests: yes;
     *                             the long-running worker: no).
     */
    public static function fromEnvironment(int $heartbeat = 0, bool $circuitBreaker = true): self
    {
        $env = static fn (string $key, string $default = ''): string => ($value = getenv($key)) === false || $value === ''
            ? $default
            : trim($value);

        return new self(
            enabled:        filter_var($env('RABBITMQ_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN),
            host:           $env('RABBITMQ_HOST', '127.0.0.1'),
            port:           (int) $env('RABBITMQ_PORT', (string) self::DEFAULT_PORT),
            user:           $env('RABBITMQ_USER'),
            password:       (string) getenv('RABBITMQ_PASSWORD'),
            vhost:          $env('RABBITMQ_VHOST', '/'),
            connectTimeout: (float) $env('RABBITMQ_CONNECT_TIMEOUT', '2.0'),
            heartbeat:      $heartbeat,
            breaker:        $circuitBreaker ? CircuitBreaker::for(CircuitBreaker::RABBITMQ) : null,
        );
    }

    /** A queue that publishes nothing (tests, misconfiguration, RABBITMQ_ENABLED=false). */
    public static function disabled(): self
    {
        return new self(enabled: false);
    }

    // -----------------------------------------------------------------------------------------
    // Publishing
    // -----------------------------------------------------------------------------------------

    /**
     * Publishes a persistent event and waits for the broker's confirm.
     *
     * @param string                              $event   Routing key, e.g. "billing.payment.recorded".
     * @param array<string, int|float|string|bool|null> $data Identifiers / amounts / statuses only.
     * @return bool true when the broker confirmed and routed the message; false otherwise (never throws
     *              for broker problems; logs the event so it can be replayed).
     * @throws InvalidArgumentException For a malformed event name or a payload containing PII (a code bug).
     */
    public function publish(string $event, array $data): bool
    {
        self::assertSafePayload($event, $data);

        $envelope = [
            'event'       => $event,
            'id'          => self::uuid4(),
            'occurred_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'data'        => $data,
        ];
        $body = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);

        $channel = $this->channel();
        if ($channel === null) {
            $this->logLost($body, 'broker unavailable or circuit open');

            return false;
        }

        $message = new AMQPMessage($body, [
            'content_type'  => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id'    => $envelope['id'],
            'timestamp'     => time(),
            'type'          => $event,
            'app_id'        => 'medcare-crm',
        ]);

        try {
            $this->publishRejected = false;
            // mandatory=true: an event with no bound queue comes back via the return listener.
            $channel->basic_publish($message, self::EXCHANGE, $event, true);
            $channel->wait_for_pending_acks_returns(self::CONFIRM_TIMEOUT);
        } catch (Throwable $e) {
            $this->fail('publish', $e);
            $this->logLost($body, 'publish failed');

            return false;
        }

        if ($this->publishRejected) {
            $this->logLost($body, 'rejected or unroutable');

            return false;
        }

        return true;
    }

    // -----------------------------------------------------------------------------------------
    // Consuming (bin/queue_worker.php)
    // -----------------------------------------------------------------------------------------

    /**
     * Consumes every work queue until $shouldStop returns true.
     * The handler receives the decoded envelope; returning acks the message, throwing rejects it to the
     * dead-letter queue (no requeue, so a poison message cannot loop forever).
     *
     * @param callable(array{event: string, id: string, occurred_at: string, data: array<string, mixed>}): void $handler
     * @param callable(): bool|null $shouldStop Polled about every 5 seconds and after each message.
     * @throws RuntimeException When the broker cannot be reached.
     */
    public function consume(callable $handler, ?callable $shouldStop = null, int $prefetch = 10): void
    {
        $channel = $this->channel();
        if ($channel === null) {
            throw new RuntimeException(sprintf('RabbitMQ is not available at %s:%d (see the error log).', $this->host, $this->port));
        }

        $channel->basic_qos(0, $prefetch, false);

        $callback = static function (AMQPMessage $message) use ($handler): void {
            try {
                $envelope = json_decode($message->getBody(), true, 16, JSON_THROW_ON_ERROR);
                if (
                    !is_array($envelope)
                    || !is_string($envelope['event'] ?? null)
                    || !is_string($envelope['id'] ?? null)
                    || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $envelope['id']) !== 1
                    || !is_string($envelope['occurred_at'] ?? null)
                    || !is_array($envelope['data'] ?? null)
                ) {
                    throw new UnexpectedValueException('Malformed message envelope.');
                }

                $handler($envelope);
                $message->ack();
            } catch (Throwable $e) {
                $text = function_exists('db_redact') ? db_redact($e->getMessage()) : $e->getMessage();
                error_log(sprintf(
                    '[QUEUE] %s rejected to %s: %s',
                    (string) ($message->getRoutingKey() ?? '?'),
                    self::DEAD_LETTER_QUEUE,
                    $text
                ));
                $message->nack(false); // requeue=false -> dead-letter exchange
            }
        };

        foreach (array_keys(self::QUEUES) as $queue) {
            $channel->basic_consume($queue, '', false, false, false, false, $callback);
        }

        while ($channel->is_consuming() && !($shouldStop !== null && $shouldStop())) {
            try {
                $channel->wait(null, false, 5.0);
            } catch (AMQPTimeoutException) {
                // idle: loop to check $shouldStop (and keep heartbeats flowing)
            }
        }
    }

    // -----------------------------------------------------------------------------------------
    // Connection
    // -----------------------------------------------------------------------------------------

    public function isAvailable(): bool
    {
        return $this->channel() !== null;
    }

    public function close(): void
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (Throwable) {
            // closing a broken connection: nothing left to do
        }
        $this->channel = null;
        $this->connection = null;
    }

    public function __destruct()
    {
        $this->close();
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
            'user'        => $this->user,
            'password'    => $this->password === '' ? '' : '[redacted]',
            'vhost'       => $this->vhost,
            'heartbeat'   => $this->heartbeat,
            'unavailable' => $this->unavailable,
        ];
    }

    private function channel(): ?AMQPChannel
    {
        if ($this->channel !== null) {
            return $this->channel;
        }
        if (!$this->enabled || $this->unavailable) {
            return null;
        }
        if (!class_exists(AMQPStreamConnection::class)) {
            $this->unavailable = true;
            error_log('[QUEUE] php-amqplib/php-amqplib is not installed (run "composer install"); events are not published.');

            return null;
        }
        if ($this->breaker !== null && !$this->breaker->allowRequest()) {
            $this->unavailable = true; // circuit open: no connect attempt this request

            return null;
        }

        try {
            // php-amqplib requires read_write_timeout >= 2 x heartbeat.
            $readWriteTimeout = max(3.0, $this->heartbeat * 2.0);

            $this->connection = new AMQPStreamConnection(
                $this->host,
                $this->port,
                $this->user,
                $this->password,
                $this->vhost,
                false,             // insist
                'AMQPLAIN',        // login method
                null,              // login response
                'en_US',           // locale
                $this->connectTimeout,
                $readWriteTimeout,
                null,              // stream context
                false,             // keepalive
                $this->heartbeat,
            );

            $channel = $this->connection->channel();
            self::declareTopology($channel);

            $channel->set_nack_handler(function (): void {
                $this->publishRejected = true;
            });
            $channel->set_return_listener(function (): void {
                $this->publishRejected = true;
            });
            $channel->confirm_select();
        } catch (Throwable $e) {
            $this->fail('connect', $e);

            return null;
        }

        $this->breaker?->recordSuccess();

        return $this->channel = $channel;
    }

    /** Idempotent: re-declaring with identical arguments is a no-op on the broker. */
    private static function declareTopology(AMQPChannel $channel): void
    {
        // exchange_declare(name, type, passive, durable, auto_delete)
        $channel->exchange_declare(self::EXCHANGE, 'topic', false, true, false);
        $channel->exchange_declare(self::DEAD_LETTER_EXCHANGE, 'fanout', false, true, false);

        // queue_declare(name, passive, durable, exclusive, auto_delete, nowait, arguments)
        $channel->queue_declare(self::DEAD_LETTER_QUEUE, false, true, false, false);
        $channel->queue_bind(self::DEAD_LETTER_QUEUE, self::DEAD_LETTER_EXCHANGE);

        foreach (self::QUEUES as $queue => $bindingKeys) {
            $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
                'x-dead-letter-exchange' => self::DEAD_LETTER_EXCHANGE,
            ]));
            foreach ($bindingKeys as $bindingKey) {
                $channel->queue_bind($queue, self::EXCHANGE, $bindingKey);
            }
        }
    }

    // -----------------------------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------------------------

    /**
     * @param array<mixed> $data
     */
    private static function assertSafePayload(string $event, array $data): void
    {
        if (preg_match('/^[a-z]+(?:\.[a-z_]+)+$/D', $event) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid event name "%s" (expected e.g. billing.payment.recorded).', $event));
        }

        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Event data must be an associative array.');
            }
            if (in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                throw new InvalidArgumentException(sprintf('Event data must not contain "%s" (PII / PCI DSS, CLAUDE.md rule 2).', $key));
            }
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException(sprintf('Event data "%s" must be a scalar (ids, amounts, statuses only).', $key));
            }
        }
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function fail(string $operation, Throwable $e): void
    {
        $this->unavailable = true;
        $this->close();
        $this->breaker?->recordFailure();

        // php-amqplib messages contain host/port and AMQP reply text - never the password.
        error_log(sprintf('[QUEUE] RabbitMQ %s failed: %s', $operation, $e->getMessage()));
    }

    /** The envelope holds ids / amounts / statuses only (enforced above), so it is safe to log for replay. */
    private function logLost(string $body, string $reason): void
    {
        error_log(sprintf('[QUEUE] Event NOT published (%s), replay manually: %s', $reason, $body));
    }
}

/**
 * Shared publisher for the current request (same pattern as db_connect()).
 * A misconfigured RABBITMQ_* value is logged and disables publishing instead of breaking the page.
 */
function message_queue(): MessageQueue
{
    static $queue = null;

    if ($queue === null) {
        try {
            $queue = MessageQueue::fromEnvironment();
        } catch (InvalidArgumentException $e) {
            error_log('[QUEUE] RabbitMQ disabled, invalid configuration: ' . $e->getMessage());
            $queue = MessageQueue::disabled();
        }
    }

    return $queue;
}
