<?php

declare(strict_types=1);

/**
 * MedCare CRM - pre-launch test gate (PHP 8.3).
 *
 * Runs before the PHP 8 application goes live. The app is only started when every step passes:
 *
 *     composer start            # runs this gate, then serves public/ (stops here if the gate fails)
 *     composer test:prelaunch   # runs only this gate
 *     php tests/tests.php       # same, without Composer (run from migrated/)
 *
 * Steps
 *  1. Runtime        - PHP version and ext-* requirements read from composer.json, vendor/ installed,
 *                      phpunit.xml.dist and both test files present.
 *  2. Database       - database/ConnectionFactory.php connection check against the migrated DB
 *                      (medcare_php8_XX): connects exactly like config/db.php::db_connect(), the schema
 *                      tables exist, EMULATE_PREPARES is off (CLAUDE.md rule 3), charset is utf8mb4.
 *                      Read-only: SELECTs on server variables and information_schema only.
 *  3. Baseline       - tests/BaselineInvoiceHelperTest.php (invoice math, MED-103 pinned; no DB).
 *  4. Regression     - tests/PatientSearchRegressionTest.php (MED-101 multi-tenant isolation, CLAUDE.md
 *                      rule 1). Writes only inside a transaction that is rolled back.
 *  5. Resilience     - tests/CircuitBreakerTest.php (config/CircuitBreaker.php; no DB / Redis / RabbitMQ).
 *
 * Gate rules
 *  - A skipped, risky, incomplete or empty test run FAILS the gate. A tenant-isolation test that was
 *    skipped (for example because the DB was unreachable) proves nothing, so it never counts as a pass
 *    (CLAUDE.md: never claim tests passed unless they ran).
 *  - Deprecations are shown but do not fail the gate: the baseline suite deliberately pins the
 *    PHP 8 "optional parameter before required" deprecation in calculate_invoice_total() until MED-103.
 *  - Every step runs even after an earlier failure, so one run shows everything that blocks the launch.
 *
 * Safety (CLAUDE.md / docs/architecture.md)
 *  - CLI only; it lives outside public/ and refuses to run under a web server.
 *  - DB_USER=root is refused (ConnectionFactory). The password is never printed; driver errors are
 *    redacted by db_redact(). The test fixtures are synthetic and contain no national_id, phone,
 *    address or card data.
 *
 * Exit code: 0 = all steps passed (safe to launch), 1 = at least one step failed (do not launch).
 */

namespace MedCare\Tests\Prelaunch;

use ConnectionFactory;
use InvalidArgumentException;
use Throwable;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const ROOT = __DIR__ . '/..';

const TEST_FILES = [
    'Baseline invoice tests (MED-103 pinned)'    => 'tests/BaselineInvoiceHelperTest.php',
    'Patient search regression (MED-101, tenant)' => 'tests/PatientSearchRegressionTest.php',
    'Circuit breaker (resilience)'               => 'tests/CircuitBreakerTest.php',
];

const PHPUNIT_BIN    = 'vendor/phpunit/phpunit/phpunit';
const PHPUNIT_CONFIG = 'phpunit.xml.dist';

/** Gate rules passed to PHPUnit 12 (see the header). */
const PHPUNIT_GATE_FLAGS = [
    '--do-not-cache-result',
    '--fail-on-skipped',
    '--fail-on-risky',
    '--fail-on-incomplete',
    '--fail-on-warning',
    '--fail-on-empty-test-suite',
];

// ---------------------------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------------------------

function heading(int $number, string $title): void
{
    echo PHP_EOL, str_repeat('=', 72), PHP_EOL, sprintf('STEP %d  %s', $number, $title), PHP_EOL, str_repeat('=', 72), PHP_EOL;
}

function line(bool $ok, string $label, string $detail = ''): void
{
    printf('  [%s] %-28s %s%s', $ok ? ' OK ' : 'FAIL', $label, $detail, PHP_EOL);
}

function path(string $relative): string
{
    return ROOT . '/' . $relative;
}

// ---------------------------------------------------------------------------------------------
// Step 1 - runtime requirements from composer.json
// ---------------------------------------------------------------------------------------------

/**
 * @return list<string> Problems found; empty when the runtime is ready.
 */
function check_runtime(): array
{
    $problems = [];

    $composer = json_decode((string) @file_get_contents(path('composer.json')), true);
    if (!is_array($composer)) {
        line(false, 'composer.json', 'missing or not valid JSON');
        return ['composer.json is missing or not valid JSON.'];
    }
    $require = (array) ($composer['require'] ?? []);

    // "php": "^8.3"  ->  >= 8.3.0 and < 9.0.0
    $constraint = (string) ($require['php'] ?? '');
    if (preg_match('/^\^(\d+)\.(\d+)/', $constraint, $m) === 1) {
        $min = sprintf('%d.%d.0', $m[1], $m[2]);
        $max = sprintf('%d.0.0', (int) $m[1] + 1);
        $ok  = version_compare(PHP_VERSION, $min, '>=') && version_compare(PHP_VERSION, $max, '<');
        line($ok, 'PHP ' . $constraint, 'running ' . PHP_VERSION);
        if (!$ok) {
            $problems[] = sprintf('PHP %s does not satisfy composer.json "php": "%s".', PHP_VERSION, $constraint);
        }
    } else {
        line(false, 'PHP version', sprintf('cannot read constraint "%s" from composer.json', $constraint));
        $problems[] = 'composer.json "php" constraint is missing or not in ^X.Y form.';
    }

    foreach (array_keys($require) as $package) {
        if (!str_starts_with((string) $package, 'ext-')) {
            continue;
        }
        $extension = substr((string) $package, 4);
        $ok = extension_loaded($extension);
        line($ok, $package, $ok ? 'loaded' : 'NOT loaded');
        if (!$ok) {
            $problems[] = sprintf('PHP extension %s (composer.json) is not loaded.', $extension);
        }
    }

    $files = [
        'vendor/autoload.php' => 'run "composer install"',
        PHPUNIT_BIN           => 'run "composer install" (phpunit/phpunit is in require-dev)',
        PHPUNIT_CONFIG        => 'PHPUnit configuration is missing',
        'tests/bootstrap.php' => 'PHPUnit bootstrap is missing',
        'database/ConnectionFactory.php' => 'connection factory is missing',
    ] + array_fill_keys(array_values(TEST_FILES), 'test file is missing');

    foreach ($files as $file => $hint) {
        $ok = is_file(path($file));
        line($ok, $file, $ok ? 'present' : $hint);
        if (!$ok) {
            $problems[] = sprintf('%s: %s.', $file, $hint);
        }
    }

    if (!function_exists('proc_open')) {
        line(false, 'proc_open()', 'disabled; PHPUnit cannot be started');
        $problems[] = 'proc_open() is disabled (disable_functions), so PHPUnit cannot be started.';
    }

    return $problems;
}

// ---------------------------------------------------------------------------------------------
// Step 2 - database connection via ConnectionFactory
// ---------------------------------------------------------------------------------------------

/**
 * @return list<string>
 */
function check_database(): array
{
    if (!is_file(path('database/ConnectionFactory.php')) || !extension_loaded('pdo_mysql')) {
        line(false, 'connection check', 'not run (see step 1)');
        return ['Database check not run: ConnectionFactory.php or ext-pdo_mysql is missing.'];
    }

    // config/config.php (pulled in by ConnectionFactory) validates the settings and throws on CLI for a
    // root DB_USER, a bad DB_PORT or DB name; report that as a failed step instead of crashing the gate.
    $level = error_reporting();
    try {
        require_once path('database/ConnectionFactory.php');
    } catch (Throwable $e) {
        line(false, 'configuration', $e->getMessage()); // names the setting only, never a value
        return ['Configuration error: ' . $e->getMessage()];
    } finally {
        error_reporting($level);
    }

    try {
        $report = ConnectionFactory::fromEnvironment(ConnectionFactory::TARGET_MIGRATED)->testConnection();
    } catch (InvalidArgumentException $e) {
        line(false, 'configuration', $e->getMessage());
        return ['Database configuration error: ' . $e->getMessage()];
    } catch (Throwable $e) {
        // ConnectionFactory never puts the password in a message; redact quoted values anyway.
        $message = db_redact($e->getMessage());
        line(false, 'connection check', $message);
        return ['Database check crashed: ' . $message];
    }

    // Same fields the ConnectionFactory CLI prints; contains no password.
    foreach (['dsn', 'user', 'server_version', 'database', 'current_user', 'sql_mode', 'elapsed_ms'] as $key) {
        if (array_key_exists($key, $report)) {
            printf('         %-28s %s%s', $key, (string) $report[$key], PHP_EOL);
        }
    }

    $problems = [];

    line($report['ok'], 'connect + schema tables', $report['ok'] ? 'all expected tables present' : (string) ($report['error'] ?? 'unknown error'));
    if (!$report['ok']) {
        $problems[] = 'Database: ' . ($report['error'] ?? 'unknown error');
    }

    if (array_key_exists('emulate_prepares', $report)) {
        $ok = $report['emulate_prepares'] === false;
        line($ok, 'EMULATE_PREPARES = false', $ok ? 'native prepared statements' : 'emulation is ON (CLAUDE.md rule 3)');
        if (!$ok) {
            $problems[] = 'PDO::ATTR_EMULATE_PREPARES is not false (CLAUDE.md rule 3).';
        }
    }

    if (array_key_exists('charset', $report)) {
        $ok = $report['charset'] === 'utf8mb4';
        line($ok, 'connection charset', $report['charset']);
        if (!$ok) {
            $problems[] = sprintf('Connection charset is %s, expected utf8mb4.', $report['charset']);
        }
    }

    return $problems;
}

// ---------------------------------------------------------------------------------------------
// Steps 3 and 4 - PHPUnit, one process per test file
// ---------------------------------------------------------------------------------------------

/**
 * @return list<string>
 */
function run_phpunit(string $label, string $testFile, bool $runtimeOk): array
{
    if (!$runtimeOk) {
        line(false, $testFile, 'not run (see step 1)');
        return [sprintf('%s not run: runtime requirements failed.', $testFile)];
    }

    $command = array_merge(
        [PHP_BINARY, path(PHPUNIT_BIN), '--configuration', path(PHPUNIT_CONFIG)],
        PHPUNIT_GATE_FLAGS,
        [path($testFile)]
    );

    // PHPUnit's own output goes straight to this console; .env is loaded again by tests/bootstrap.php.
    // The array form of proc_open() bypasses the shell, so paths with spaces need no quoting.
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, ROOT);
    if (!is_resource($process)) {
        line(false, $testFile, 'PHPUnit could not be started');
        return [sprintf('%s: PHPUnit could not be started.', $testFile)];
    }
    fclose($pipes[0]); // no interactive input

    $exitCode = proc_close($process);
    $ok = $exitCode === 0;

    echo PHP_EOL;
    line($ok, $label, $ok ? 'passed' : sprintf('PHPUnit exit code %d', $exitCode));

    return $ok ? [] : [sprintf('%s failed (PHPUnit exit code %d; skipped/risky/incomplete tests count as failures).', $testFile, $exitCode)];
}

// ---------------------------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------------------------

$args = array_slice($argv ?? [], 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo 'Usage: php tests/tests.php    (or: composer test:prelaunch / composer start)', PHP_EOL,
        'Runs the MedCare pre-launch gate. Exit 0 = safe to launch, 1 = do not launch.', PHP_EOL;
    exit(0);
}

printf('MedCare CRM pre-launch gate  |  PHP %s  |  %s%s', PHP_VERSION, date('Y-m-d H:i:s'), PHP_EOL);

$started = hrtime(true);
$results = [];

heading(1, 'Runtime requirements (composer.json)');
$problems = check_runtime();
$runtimeOk = $problems === [];
$results['1. Runtime requirements'] = $problems;

heading(2, 'Database connection (database/ConnectionFactory.php, migrated DB)');
$results['2. Database connection'] = check_database();

$step = 3;
foreach (TEST_FILES as $label => $testFile) {
    heading($step, $label . '  -  ' . $testFile);
    $results[sprintf('%d. %s', $step, $label)] = run_phpunit($label, $testFile, $runtimeOk);
    $step++;
}

// ---------------------------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------------------------

echo PHP_EOL, str_repeat('=', 72), PHP_EOL, 'SUMMARY', PHP_EOL, str_repeat('=', 72), PHP_EOL;

$failed = 0;
foreach ($results as $name => $stepProblems) {
    printf('  %-48s %s%s', $name, $stepProblems === [] ? 'PASS' : 'FAIL', PHP_EOL);
    foreach ($stepProblems as $problem) {
        echo '      - ', $problem, PHP_EOL;
    }
    $failed += $stepProblems === [] ? 0 : 1;
}

printf('%s  Elapsed: %.1f s%s', PHP_EOL, (hrtime(true) - $started) / 1e9, PHP_EOL);

if ($failed === 0) {
    echo '  GATE PASSED - all steps passed; the application may be launched.', PHP_EOL;
    exit(0);
}

fprintf(STDERR, '  GATE FAILED - %d of %d steps failed; do NOT launch the application.%s', $failed, count($results), PHP_EOL);
exit(1);
