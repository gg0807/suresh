# MedCare CRM - Architecture (PHP 8.3 migration target)

_Last updated: 2026-12-02. Describes the code in `migrated/`; the untouched legacy source is `../training/` (PHP 5.6)._

## Overview
MedCare CRM (product version `APP_VERSION = 5.7.2-legacy`, unchanged) is a multi-tenant clinic management application originally built on **PHP 5.6** and **MySQL 5.7**. The `migrated/` tree is the migration target:

| | Legacy (`../training/`) | Target (`migrated/`) |
|---|---|---|
| Runtime | PHP 5.6 | **PHP 8.3** (`composer.json`: `"php": "^8.3"`), `declare(strict_types=1)` in migrated files |
| Database access | `mysql_*`, string-built SQL | **PDO**, prepared statements, `ATTR_EMULATE_PREPARES => false` |
| Database | `medcare_legacy_XX` | `medcare_php8_XX` (MariaDB 12 / MySQL 8, InnoDB, utf8mb4) |
| Cache / queue | none | Redis (`predis/predis`), RabbitMQ (`php-amqplib/php-amqplib`) |
| Resilience | none | Circuit breakers, connect timeouts, Docker restart/health policies |

Each clinic is isolated by a `tenant_id` stored in `$_SESSION['tenant_id']` at login (`includes/auth.php`). Every trainee connects as `traineeXX` - **never `root`** (CLAUDE.md) - to `medcare_legacy_XX` and `medcare_php8_XX`.

### Request flow
```
browser ─> public/*.php ─> includes/auth.php (session, tenant_id) ─> classes/*Manager (tenant-bound)
                                                                      │
              config/config.php (.env, constants) <── config/db.php ──┤── PDO ──> MariaDB  [breaker: database]
                                                    config/redis.php ─┤── Redis           [breaker: redis]     (cache, fail-open)
                                                 config/rabbitmq.php ─┘── RabbitMQ        [breaker: rabbitmq]  (events after commit)
                                                                              │
                                                     bin/queue_worker.php <───┘ ──> audit_logs
```

## Entry Points (`public/`)
| File | Purpose | Migration status |
|---|---|---|
| `index.php` | Session login/logout and main menu | Runs on PHP 8.3 via migrated `auth.php`; page itself not yet strict-typed (legacy header) |
| `patients.php` | Patient directory, search, inline creation | **Migrated** (strict types, request-value guards, strict comparisons); all data via `PatientManager` |
| `appointments.php` | Appointment listing and scheduling | **Not migrated**: string-built SQL with `db_escape()`, missing patient/doctor tenant check (`appointments.php:23`) - see MED-102 |
| `billing.php` | Invoice list, total preview, payment recording | Page not yet strict-typed; business logic in migrated `BillingManager` |
| `reports.php` | Clinic revenue / doctor utilisation, CSV export | **Migrated** (PDO bound params, joins pinned to tenant) - MED-104 / MED-105 |
| `pii_audit.php` | Exercise 02 code-audit tool | Training/dev tool only - **do not deploy to production** |

## Configuration Layer (`config/`)
All settings come from environment variables; `config/config.php` loads `migrated/.env` for local runs and **real environment variables always win** (Docker Compose, CI). `.env` lives outside `public/` and is never served.

### `config/config.php`
- `medcare_load_env()` - KEY=VALUE loader for `.env` (quotes stripped, only plain variable names, existing env not overwritten); helpers `medcare_env()` / `medcare_env_bool()`.
- `AppConfig` (`final readonly class`, typed class constants) parses and validates every setting once; `app_config()` returns the shared instance. Fails fast for `DB_USER=root` (CLAUDE.md), a non-numeric / out-of-range `DB_PORT` and a DB name that is not a plain identifier: generic HTTP 500 on the web (details in the server log), an exception on the CLI (the pre-launch gate reports it as a failed step). `DB_PASS` / `LEGACY_CRYPTO_KEY` are `#[\SensitiveParameter]` and redacted by `__debugInfo()`.
- Error handling: `error_reporting(E_ALL)`; web requests **log** errors and display them only with `APP_DEBUG=true`; CLI keeps its own display settings.
- Legacy constants kept (same names and values): `APP_NAME`, `APP_VERSION`, `TAX_RATE = 0.09` (9% GST), `DB_HOST`, `DB_PORT` (now `int`, default 3306), `DB_USER`, `DB_PASS`, `DB_NAME` (= `DB_NAME_MIGRATED ?: DB_NAME`, i.e. `medcare_php8_XX`), `LOG_FILE` (`logs/app.log`), `LEGACY_CRYPTO_KEY` (env-overridable; default is still the legacy static key so existing encrypted notes decrypt).
- Timezone from `APP_TIMEZONE` (validated, default `Asia/Singapore`).

### `config/db.php` - PDO data access
- Keeps the legacy procedural API so existing callers work: `db_connect()`, `db_query($sql, $params)`, `db_fetch_all()`, `db_fetch_assoc()`, `db_num_rows()`, `db_last_insert_id()`, `db_affected_rows()`; `db_escape()` is **deprecated** (pass `$params` instead).
- Connection: DSN `charset=utf8mb4`, `ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`, `FETCH_ASSOC`, `STRINGIFY_FETCHES => true` (rows as strings, like `mysql_fetch_assoc()`), `ATTR_TIMEOUT = DB_CONNECT_TIMEOUT` (default 5 s), `SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'`. `host:port` in `DB_HOST` is still accepted.
- Transactions for multi-table writes: `db_begin_transaction()`, `db_commit()`, `db_rollback()`.
- `db_redact()` masks quoted literals before anything is logged (driver errors and SQL), so patient data / card numbers never reach the logs.
- `db_connect()` is guarded by the `database` circuit breaker; `db_unavailable()` ends the request with **HTTP 503 + `Retry-After`** and a generic message (no connection details to the browser).
- `db_query()` still returns `false` on failure instead of throwing (legacy contract).

### `config/redis.php` - cache (`RedisCache`, `redis_cache()`)
- **Fail-open**: if `predis` is missing, Redis is down or a command fails, every call behaves like a cache miss; the first failure is logged once and Redis is skipped for the rest of the request.
- **Tenant isolation**: keys built with `RedisCache::tenantKey($tenantId, ...)` → `t:{tenant_id}:...`; raw user input is hashed (`hashKeyPart()`, SHA-256), never put in a key.
- **Invalidation**: versioned namespaces (`namespaceVersion()` / `invalidateNamespace()` = one `INCR`); no `KEYS`/`SCAN`.
- Values are JSON (never `unserialize()`); `null` is not cached. Password kept out of `var_dump()` (`#[\SensitiveParameter]`, `__debugInfo()`).

| Key (after prefix `medcare:`) | Written by | TTL |
|---|---|---|
| `t:{tenant}:patients:search:ver` / `...:v{n}:{sha256(keyword, status)}` | `PatientManager::searchPatients()` | 60 s |
| `t:{tenant}:invoices:list:ver` / `...:v{n}:{status\|all}` | `BillingManager::listInvoices()` | 30 s |
| `t:0:queue:processed:{message uuid}` | `bin/queue_worker.php` (dedupe) | 7 days |

The cache is **bypassed while the PDO connection is inside a transaction**, so uncommitted rows (including rolled-back test fixtures) are never cached. `getPatientById()` is never cached (it returns `national_id`).

### `config/rabbitmq.php` - events (`MessageQueue`, `message_queue()`)
- Topology (durable, declared idempotently by publisher and worker): topic exchange `medcare.events` → queues `medcare.billing` (`billing.#`) and `medcare.patients` (`patient.#`); rejected messages → fanout `medcare.events.dlx` → `medcare.events.dead`.
- Envelope: `{"event", "id" (UUID v4), "occurred_at" (ISO 8601), "data"}`; persistent, `mandatory`, publisher-confirmed (3 s).
- **Publish after commit only.** Inside a caller's open transaction the managers do not publish; the caller does after its commit.
- **PII / PCI guard**: `publish()` throws for payload keys such as `national_id`, `card_number`, `phone`, `email`, `dob`, names, `address`, and for non-scalar values.
- **Fail-safe**: broker down / library missing / circuit open → `publish()` returns `false` and logs the (PII-free) envelope for manual replay; the business write is never undone. There is no outbox table yet (see Known Gaps).
- Consumers are at-least-once: a handler that returns acks, a handler that throws nacks to the dead-letter queue (no requeue loop).

| Event | Publisher | `data` | Consumer action |
|---|---|---|---|
| `billing.payment.recorded` | `BillingManager::recordPayment()` | `tenant_id, invoice_id, payment_id, reference_no, amount, payment_method, invoice_status, recorded_by` | `audit_logs` row: action `payment.recorded`, entity `invoice` |
| `patient.created` | `PatientManager::createPatient()` | `tenant_id, patient_id` | `audit_logs` row: action `patient.created`, entity `patient` |

### `config/CircuitBreaker.php` - resilience
- `CircuitBreaker` with states `CircuitState::Closed / Open / HalfOpen`. CLOSED → OPEN after `failure_threshold` failures within `window_seconds`; OPEN → HALF_OPEN after `open_seconds`, with **exactly one exclusive probe** (atomic file create); probe success → CLOSED, probe failure → OPEN with a fresh timer. A probe whose process died expires after `open_seconds`.
- API: `CircuitBreaker::for($name)` (shared, env-configured), `allowRequest()`, `recordSuccess()`, `recordFailure()`, `call($operation, $fallback)` (throws `CircuitOpenException` when open and no fallback), `retryAfterSeconds()`, `reset()`, `snapshot()`.
- State stores: `FileCircuitBreakerStore` (default; one JSON file per breaker in `CIRCUIT_BREAKER_DIR`, shared by every Apache worker and CLI process, atomic temp-file + rename) and `MemoryCircuitBreakerStore` (per process; tests/CLI).
- **The breaker can never take the app down**: if its state cannot be read or written it acts as CLOSED and logs once per process. Healthy hot path is read-only.
- CLI: `php config/CircuitBreaker.php [--reset | --reset=<name>]` (exit 1 if any breaker is not closed).

| Breaker | Guarded call | Behaviour while open |
|---|---|---|
| `database` | `config/db.php::db_connect()` | HTTP 503 + `Retry-After`, no connect attempt |
| `redis` | `RedisCache` connect | cache miss, data read from MariaDB |
| `rabbitmq` | `MessageQueue` publisher connect | event logged for replay; the payment / patient write is already committed |

Bypassed on purpose: `database/ConnectionFactory.php` (a connection check must really try) and `bin/queue_worker.php` (exits 1; Docker's restart policy retries).

### Environment variables
| Variable | Default | Used by |
|---|---|---|
| `DB_HOST`, `DB_PORT` | - / `3306` | `config.php`, `db.php`, `ConnectionFactory` |
| `DB_USER`, `DB_PASS` | - | `traineeXX` only; `root` / empty is refused by `ConnectionFactory` and `TestDatabase` |
| `DB_NAME` / `DB_NAME_MIGRATED` | - | legacy `medcare_legacy_XX` / target `medcare_php8_XX` (Docker maps `DB_NAME_MIGRATED` → `DB_NAME`) |
| `DB_NAME_TEST` | unset | Optional isolated PHPUnit DB (`tests/Support/TestDatabase.php`) |
| `DB_CONNECT_TIMEOUT` | `5` | `db_connect()` |
| `APP_DEBUG` | `false` | `config.php`: display PHP errors in the browser (local development only) |
| `APP_TIMEZONE` | `Asia/Singapore` | `config.php` |
| `LEGACY_CRYPTO_KEY` | legacy static key | `encrypt_note_legacy()` |
| `REDIS_ENABLED`, `REDIS_HOST`, `REDIS_PORT` | `true`, `127.0.0.1`, `6379` | `RedisCache` |
| `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_DATABASE`, `REDIS_PREFIX` | empty, empty, `0`, `medcare:` | `RedisCache` |
| `REDIS_TIMEOUT`, `REDIS_TLS` | `1.0`, `false` | `RedisCache` |
| `RABBITMQ_ENABLED`, `RABBITMQ_HOST`, `RABBITMQ_PORT` | `true`, `127.0.0.1`, `5672` | `MessageQueue` |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD`, `RABBITMQ_VHOST` | required when enabled, -, `/` | `MessageQueue` |
| `RABBITMQ_CONNECT_TIMEOUT` | `2.0` | `MessageQueue` (heartbeat 0 for web, 30 for the worker) |
| `CIRCUIT_BREAKER_ENABLED` | `true` | all breakers |
| `CIRCUIT_BREAKER_FAILURE_THRESHOLD`, `_OPEN_SECONDS`, `_WINDOW_SECONDS` | `5`, `30`, `60` | all breakers; per-breaker override `CIRCUIT_BREAKER_<NAME>_<SETTING>` (e.g. `CIRCUIT_BREAKER_DATABASE_OPEN_SECONDS`) |
| `CIRCUIT_BREAKER_STORE`, `CIRCUIT_BREAKER_DIR` | `file`, `<sys temp>/medcare-circuit` (Docker: `/var/lib/medcare/circuit`) | breaker state |

A misconfigured Redis / RabbitMQ / breaker value is logged and falls back to "disabled" or the default - it never breaks a page.

## Domain Layer
### `includes/auth.php`
Session guard (`require_login()`), `current_tenant_id()`, `current_user_id()`, `current_user_role()`. `authenticate_user()` uses `password_verify()` only (bcrypt in the seed data; no `md5()` path, non-`password_hash()` values are refused), a dummy hash for unknown usernames (constant timing), and session id regeneration on login. `users` is not tenant-scoped (`username` is globally unique); the user's `tenant_id` goes into the session.

### `includes/helpers.php`
PHP 8 compatibility pass, names and formulas unchanged: `sanitize_input()`, `validate_email_legacy()` / `validate_phone_legacy()` (`preg_match` instead of `ereg`/`eregi`), `parse_tags_legacy()` / `format_tags_legacy()`, `calculate_invoice_total()` (MED-103 tax order **unchanged, pending Finance**), `encrypt_note_legacy()` (OpenSSL equivalent of the old `mcrypt` call; still static key/IV), `log_crm_event()` (writes `LOG_FILE`; **still logs the raw context array** - callers must pass identifiers only).

### `classes/PatientManager.php`
`new PatientManager(int $tenantId, ?PDO $pdo = null, ?RedisCache $cache = null, ?MessageQueue $queue = null)`.
- `searchPatients(?string $keyword = '', ?string $status = '')` - MED-101 fixes: `OR` conditions parenthesised inside `tenant_id`, strict status comparison (`''` / `'0'` = all statuses); never returns `national_id`; cached 60 s.
- `getPatientById(int)` - tenant-scoped, not cached.
- `createPatient(array $data)` - validation (email, phone, dob, gender), no raw-payload logging, invalidates the tenant's search cache, publishes `patient.created`.

### `classes/BillingManager.php`
`new BillingManager(int $tenantId, ?PDO $pdo = null, ?RedisCache $cache = null, ?MessageQueue $queue = null)` - migrated from the PHP 4-style class (`create_function()`, `mysql_*` removed).
- `listInvoices(mixed $status = null)` - tenant-scoped, join pinned with `p.tenant_id = i.tenant_id`, ordered by `total_due DESC, id`; unknown status returns `[]`; cached 30 s.
- `recordPayment(...)` - **MED-103 items 1-3**: one transaction with `SELECT ... FOR UPDATE`, deadlock retry (3 attempts), rejects amounts `<= 0`, sub-cent amounts and overpayment (integer-cent arithmetic); the card number is never logged, stored, cached or queued (`#[\SensitiveParameter]`). Inside a caller's transaction a DB error is rethrown and publishing is left to the caller. Invalidates the invoice cache and publishes `billing.payment.recorded` after commit.
- `countBillableItems(Countable|array|null)` - `null` → 0 (PHP 5.6 behaviour, no TypeError).

### `bin/queue_worker.php`
CLI consumer (`composer queue:work`, or the `queue-worker` Docker service): writes one `audit_logs` row per event, validates every id, dedupes by message id in Redis (without Redis a redelivery can duplicate a row, never lose one), reconnects to MariaDB after idle timeouts, stops cleanly on SIGTERM/SIGINT.

### `database/ConnectionFactory.php`
Read-only connection check with exactly the `db_connect()` settings (`composer db:check`, `--legacy`, `--all`); throws instead of `exit()`, validates host/DB names, refuses `root`, redacts driver messages.

## Database
Schema `database/schema_php8_tables.sql` (InnoDB, utf8mb4, strict-mode-safe dates, `password_hash` column): `tenants`, `users`, `patients`, `appointments`, `invoices`, `payments`, `audit_logs`. Seed data: `database/seed_php8_tables.sql`. Provisioning of the 20 trainee users/databases: `database/provision_20_*`.

## Testing & Launch Gate (`tests/`)
| Test | Needs | Covers |
|---|---|---|
| `BaselineInvoiceHelperTest.php` | nothing | Pins `calculate_invoice_total()` incl. MED-103 behaviour (`#[Group('MED-103')]`) |
| `PatientSearchRegressionTest.php` | test DB (`TestDatabase`: `DB_NAME_TEST`, else `DB_NAME_MIGRATED`) | MED-101 tenant isolation; fixtures inside a rolled-back transaction |
| `CircuitBreakerTest.php` | nothing | All breaker transitions, `call()`, stores, env config (`#[Group('resilience')]`) |

`tests/tests.php` is the **pre-launch gate** (`composer start` runs it before serving): 1 runtime requirements read from `composer.json`, 2 database connection via `ConnectionFactory` (schema present, `EMULATE_PREPARES` off, utf8mb4), 3-5 the three test files. Skipped, risky, incomplete or empty test runs **fail** the gate; deprecations are shown but do not. Exit 0 = launch, 1 = do not launch.

## Composer (`composer.json`)
- Runtime: `php ^8.3`, `ext-json`, `ext-pdo`, `ext-pdo_mysql`, `php-amqplib/php-amqplib ^3.7` (needs `ext-sockets`), `predis/predis ^2.3 || ^3.0`. Dev: `phpunit/phpunit ^12.0`.
- Autoload: classmap `classes/`; dev PSR-4 `MedCare\Tests\` → `tests/`. Legacy entry points do not load the autoloader; `config/redis.php` and `config/rabbitmq.php` include `vendor/autoload.php` when present.

| Script | Does |
|---|---|
| `composer test` | Full PHPUnit suite |
| `composer test:prelaunch` | Pre-launch gate (`tests/tests.php`) |
| `composer start` | Gate, then `php -S 127.0.0.1:8000 -t public` only if every step passed |
| `composer db:check` | Read-only connection check of `medcare_php8_XX` |
| `composer queue:work` | RabbitMQ consumer (`bin/queue_worker.php`) |
| `composer circuit:status` / `circuit:reset` | Show / force-close the circuit breakers |

## Docker
`migrated/docker-compose.yml`: `php56-legacy` (:8056), `php83-target` (:8083), `queue-worker`, `redis` (7.4, no persistence, 128 MB `volatile-lru`, 127.0.0.1:6379), `rabbitmq` (4.1 management, 127.0.0.1:5672 / :15672, durable volume). `../training/docker-compose.yml` runs the legacy exercise by default and the migrated stack on :8084 with `--profile migrated`.
- `docker/Dockerfile.php83`: `pdo pdo_mysql mysqli sockets pcntl`; `default_socket_timeout = 10`, `mysqlnd.net_read_timeout = 60`; `CIRCUIT_BREAKER_DIR=/var/lib/medcare/circuit` (setgid, group `www-data`); HTTP liveness health check on `index.php` (no DB access, so a DB outage does not mark the container unhealthy).
- All long-running services: `restart: unless-stopped`, health checks, log rotation (3 × 10 MB). The web container depends on Redis/RabbitMQ for start order only, never for health. The worker gets a 30 s stop grace period.
- `*_local_only` default credentials in the compose files are for the local stack only; set `REDIS_PASSWORD`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD` in `.env` for anything shared.

## Critical Compliance & Security Boundaries (CLAUDE.md)
1. **Multi-Tenant Isolation**: Every query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to the authenticated `tenant_id`, with parentheses around `OR` conditions. In code: managers are constructed with the session tenant and bind `:tenant_id` on every query; joins are pinned to the same tenant; Redis keys are tenant-prefixed; events carry `tenant_id` and the worker writes it to `audit_logs`.
2. **PCI DSS & PII**: Patient `national_id`, DOB, clinical notes and payment card details MUST NEVER be logged in plain text or included in prompts, logs, test outputs, external AI prompts, embeddings or chat logs. In code: `db_redact()` on every DB error, card numbers dropped in `recordPayment()`, PII keys rejected by `MessageQueue::publish()`, hashed cache keys, `national_id` never cached, breaker logs hold names/states/counters only, synthetic test fixtures.
3. **Database Integrity**: Use PDO prepared statements (`EMULATE_PREPARES => false`) and transactions for multi-table writes. Payment recording (`payments` insert + `invoices` update) is atomic (`BillingManager::recordPayment()`).

## Engineering & Review Discipline (CLAUDE.md)
- Cite exact `file:line` references for all findings; separate **Confirmed Findings**, **Hypotheses** and **Missing Requirements**.
- Keep PHP 8.3 compatibility fixes in separate commits from structural refactoring (e.g. the `BillingManager` PHP 8 / MED-103 migration apart from the Redis / RabbitMQ / circuit-breaker work).
- Never claim tests or static analysis passed unless they were run and the output observed.

## Known Gaps (open work, from the current code)
- `public/appointments.php` still builds SQL by string concatenation with `db_escape()` and does not check that the patient/doctor belong to the tenant (`appointments.php:23`) - rule 1 / MED-102.
- `log_crm_event()` (`includes/helpers.php`) still writes the raw context array; safe only while callers pass identifiers (rule 2).
- MED-103 item 4: GST before/after insurance in `calculate_invoice_total()` awaits Finance; a negative `total_due` is still possible.
- `encrypt_note_legacy()` still defaults to the legacy static `LEGACY_CRYPTO_KEY` and a static IV (overridable via env, but rotating it needs a re-encryption of stored notes).
- With `error_reporting(E_ALL)` now on, the not-yet-migrated pages (`index.php`, `billing.php`, `appointments.php`) will log PHP 8 notices such as "Undefined array key" until they are migrated.
- `index.php`, `billing.php`, `appointments.php` are not yet `strict_types` / strict-comparison clean.
- Cached search and invoice rows contain contact details and patient names in Redis (tenant-scoped, short TTL, password-protected) - a compliance decision; `REDIS_ENABLED=false` turns caching off.
- Events published while RabbitMQ is down are only logged for manual replay (no transactional outbox).
- `BillingManager` (MED-103 fixes) and the Redis / RabbitMQ integration have no PHPUnit tests yet (`docs/coding-standards.md` §6).
