<?php

declare(strict_types=1);

namespace MedCare\Tests;

use CircuitBreaker;
use CircuitBreakerStore;
use CircuitOpenException;
use CircuitState;
use FileCircuitBreakerStore;
use InvalidArgumentException;
use LogicException;
use MemoryCircuitBreakerStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Unit tests for config/CircuitBreaker.php.
 *
 * No database, Redis, RabbitMQ or network access, and no sleep(): elapsed time is simulated by moving the
 * timestamps in the stored record back ("time travel"), and stale probe files are aged with touch().
 * Two CircuitBreaker instances on the same store stand in for two PHP processes (Apache workers).
 *
 * error_log() output is redirected to a temp file per test (see captureErrorLog()), so transition logging
 * can be asserted and the PHPUnit / pre-launch gate output stays clean. No PII is involved anywhere.
 */
#[Group('resilience')]
final class CircuitBreakerTest extends TestCase
{
    private const string NAME = 'test-dep';

    /** Environment keys CircuitBreaker::for() reads; saved and restored around every test. */
    private const array ENV_KEYS = [
        'CIRCUIT_BREAKER_ENABLED',
        'CIRCUIT_BREAKER_FAILURE_THRESHOLD',
        'CIRCUIT_BREAKER_OPEN_SECONDS',
        'CIRCUIT_BREAKER_WINDOW_SECONDS',
        'CIRCUIT_BREAKER_STORE',
        'CIRCUIT_BREAKER_DIR',
        'CIRCUIT_BREAKER_TEST_DEP_FAILURE_THRESHOLD',
        'CIRCUIT_BREAKER_TEST_DEP_OPEN_SECONDS',
    ];

    private MemoryCircuitBreakerStore $store;
    private string $logFile;

    /** error_log target before captureErrorLog() redirected it; null while not redirected. */
    private string|false|null $previousErrorLog = null;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var list<string> Temp directories created by FileCircuitBreakerStore tests. */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/config/CircuitBreaker.php';
    }

    protected function setUp(): void
    {
        $this->store = new MemoryCircuitBreakerStore();

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'cb-log-');

        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        self::resetSharedState();
    }

    protected function tearDown(): void
    {
        // PHPUnit normally restores error_log itself when its capture ends; only undo our redirect if it
        // is still in place (PHPUnit could not start a capture, e.g. tmpfile() unavailable).
        if ($this->previousErrorLog !== null && ini_get('error_log') === $this->logFile) {
            ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        }
        @unlink($this->logFile);

        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        self::resetSharedState();

        // Reverse order: nested directories are removed before their parents.
        foreach (array_reverse($this->tempDirs) as $dir) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // CLOSED
    // ---------------------------------------------------------------------------------------------

    public function testNewBreakerIsClosedAndAllowsCalls(): void
    {
        $breaker = $this->breaker();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertTrue($breaker->allowRequest());
        self::assertSame(0, $breaker->retryAfterSeconds());
    }

    public function testStaysClosedBelowTheFailureThreshold(): void
    {
        $breaker = $this->breaker(threshold: 3);

        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertSame(2, $breaker->snapshot()['failures']);
        self::assertTrue($breaker->allowRequest());
    }

    public function testSuccessResetsTheFailureCount(): void
    {
        $breaker = $this->breaker(threshold: 3);

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertSame(2, $breaker->snapshot()['failures']);
    }

    public function testFailuresOutsideTheWindowStartANewCount(): void
    {
        $breaker = $this->breaker(threshold: 3, window: 60);

        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->travel('last_failure_at', 61); // the last failure is now older than the window
        $breaker->recordFailure();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertSame(1, $breaker->snapshot()['failures']);
    }

    public function testSuccessOnAHealthyBreakerDoesNotWriteToTheStore(): void
    {
        $store = $this->countingStore();
        $breaker = new CircuitBreaker(self::NAME, $store);

        $breaker->allowRequest();
        $breaker->recordSuccess();
        $breaker->recordSuccess();

        self::assertSame(0, $store->saves, 'The hot path (healthy dependency) must be read-only.');
    }

    // ---------------------------------------------------------------------------------------------
    // CLOSED -> OPEN
    // ---------------------------------------------------------------------------------------------

    public function testOpensWhenTheThresholdIsReached(): void
    {
        $breaker = $this->breaker(threshold: 3, open: 30);

        $this->fail3($breaker);

        self::assertSame(CircuitState::Open, $breaker->state());
        self::assertFalse($breaker->allowRequest());
        self::assertSame(30, $breaker->retryAfterSeconds());
        self::assertStringContainsString('[CIRCUIT] test-dep OPEN after 3 failures within 60 s', $this->log());
    }

    public function testOpenStateIsSharedWithOtherProcesses(): void
    {
        $this->fail3($this->breaker(threshold: 3));

        $otherProcess = $this->breaker(threshold: 3);

        self::assertSame(CircuitState::Open, $otherProcess->state());
        self::assertFalse($otherProcess->allowRequest());
    }

    public function testRetryAfterCountsDownWhileOpen(): void
    {
        $breaker = $this->breaker(threshold: 3, open: 30);
        $this->fail3($breaker);

        $this->travel('opened_at', 20);

        self::assertSame(10, $breaker->retryAfterSeconds());
        self::assertFalse($breaker->allowRequest());
    }

    public function testALateFailureWhileOpenDoesNotRestartTheTimer(): void
    {
        $breaker = $this->breaker(threshold: 3);
        $this->fail3($breaker);
        $openedAt = $this->store->load(self::NAME)['opened_at'];

        // A request that started before the circuit opened reports its failure afterwards.
        $this->breaker(threshold: 3)->recordFailure();

        self::assertSame($openedAt, $this->store->load(self::NAME)['opened_at']);
    }

    // ---------------------------------------------------------------------------------------------
    // OPEN -> HALF_OPEN -> CLOSED / OPEN
    // ---------------------------------------------------------------------------------------------

    public function testAfterTheCoolDownExactlyOneProcessProbes(): void
    {
        $probe = $this->breaker(threshold: 3, open: 30);
        $other = $this->breaker(threshold: 3, open: 30);
        $this->fail3($probe);
        $this->travel('opened_at', 31);

        self::assertTrue($probe->allowRequest(), 'First caller after the cool-down becomes the probe.');
        self::assertSame(CircuitState::HalfOpen, $probe->state());
        self::assertFalse($other->allowRequest(), 'Other processes keep failing fast while the probe runs.');
        self::assertTrue($probe->allowRequest(), 'The probe process itself may keep working.');
        self::assertStringContainsString('[CIRCUIT] test-dep HALF_OPEN', $this->log());
    }

    public function testSuccessfulProbeClosesTheCircuitForEveryone(): void
    {
        $probe = $this->breaker(threshold: 3);
        $other = $this->breaker(threshold: 3);
        $this->fail3($probe);
        $this->travel('opened_at', 31);

        self::assertTrue($probe->allowRequest());
        $probe->recordSuccess();

        self::assertSame(CircuitState::Closed, $other->state());
        self::assertSame(0, $other->snapshot()['failures']);
        self::assertTrue($other->allowRequest());
        self::assertStringContainsString('[CIRCUIT] test-dep CLOSED: dependency recovered', $this->log());
    }

    public function testFailedProbeReopensWithAFreshTimer(): void
    {
        $probe = $this->breaker(threshold: 3, open: 30);
        $other = $this->breaker(threshold: 3, open: 30);
        $this->fail3($probe);
        $this->travel('opened_at', 31);

        self::assertTrue($probe->allowRequest());
        $probe->recordFailure();

        self::assertSame(CircuitState::Open, $other->state());
        self::assertSame(30, $other->retryAfterSeconds());
        self::assertFalse($other->allowRequest());
        self::assertStringContainsString('[CIRCUIT] test-dep OPEN again: probe failed', $this->log());
    }

    public function testFailedProbeReleasesTheProbeForTheNextCoolDown(): void
    {
        $probe = $this->breaker(threshold: 3);
        $other = $this->breaker(threshold: 3);
        $this->fail3($probe);
        $this->travel('opened_at', 31);

        self::assertTrue($probe->allowRequest());
        $probe->recordFailure();
        $this->travel('opened_at', 31);

        self::assertTrue($other->allowRequest(), 'A new probe must be possible after the next cool-down.');
    }

    // ---------------------------------------------------------------------------------------------
    // call()
    // ---------------------------------------------------------------------------------------------

    public function testCallReturnsTheResultAndRecordsSuccess(): void
    {
        $breaker = $this->breaker(threshold: 3);
        $breaker->recordFailure();

        self::assertSame('ok', $breaker->call(static fn (): string => 'ok'));
        self::assertSame(0, $breaker->snapshot()['failures']);
    }

    public function testCallRethrowsTheOperationExceptionAndRecordsFailure(): void
    {
        $breaker = $this->breaker(threshold: 3);

        try {
            $breaker->call(static fn () => throw new RuntimeException('boom'));
            self::fail('Expected the operation exception to be rethrown.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(1, $breaker->snapshot()['failures']);
    }

    public function testCallThrowsCircuitOpenExceptionWithoutRunningTheOperation(): void
    {
        $breaker = $this->breaker(threshold: 3, open: 30);
        $this->fail3($breaker);
        $ran = false;

        try {
            $breaker->call(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('Expected CircuitOpenException.');
        } catch (CircuitOpenException $e) {
            self::assertSame(self::NAME, $e->breaker);
            self::assertSame(30, $e->retryAfterSeconds);
        }

        self::assertFalse($ran, 'An open circuit must not call the dependency.');
    }

    public function testCallUsesTheFallbackWhenOpen(): void
    {
        $breaker = $this->breaker(threshold: 3);
        $this->fail3($breaker);

        $result = $breaker->call(
            static fn (): string => 'live',
            static fn (\Throwable $e): string => $e instanceof CircuitOpenException ? 'cached' : 'wrong'
        );

        self::assertSame('cached', $result);
    }

    public function testCallUsesTheFallbackWhenTheOperationFails(): void
    {
        $breaker = $this->breaker(threshold: 3);

        $result = $breaker->call(
            static fn () => throw new RuntimeException('boom'),
            static fn (\Throwable $e): string => 'fallback: ' . $e->getMessage()
        );

        self::assertSame('fallback: boom', $result);
        self::assertSame(1, $breaker->snapshot()['failures']);
    }

    // ---------------------------------------------------------------------------------------------
    // reset(), disabled, validation
    // ---------------------------------------------------------------------------------------------

    public function testResetClosesAnOpenCircuit(): void
    {
        $breaker = $this->breaker(threshold: 3);
        $this->fail3($breaker);

        $breaker->reset();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertSame(0, $breaker->snapshot()['failures']);
        self::assertTrue($this->breaker(threshold: 3)->allowRequest());
    }

    public function testResetReleasesAHeldProbe(): void
    {
        $probe = $this->breaker(threshold: 3);
        $this->fail3($probe);
        $this->travel('opened_at', 31);
        self::assertTrue($probe->allowRequest());

        $probe->reset();
        $this->fail3($probe);
        $this->travel('opened_at', 31);

        self::assertTrue($this->breaker(threshold: 3)->allowRequest(), 'The old probe must not block the next one.');
    }

    public function testDisabledBreakerAlwaysAllowsAndNeverWrites(): void
    {
        $breaker = new CircuitBreaker(self::NAME, $this->store, failureThreshold: 1, enabled: false);

        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertTrue($breaker->allowRequest());
        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertNull($this->store->load(self::NAME));
        self::assertFalse($breaker->snapshot()['enabled']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidConstructorArguments')]
    public function testConstructorRejectsInvalidSettings(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CircuitBreaker(...['name' => self::NAME, 'store' => $this->store, ...$arguments]);
    }

    public static function invalidConstructorArguments(): iterable
    {
        yield 'upper-case name'       => [['name' => 'Redis']];
        yield 'name with path chars'  => [['name' => '../etc/passwd']];
        yield 'empty name'            => [['name' => '']];
        yield 'zero threshold'        => [['failureThreshold' => 0]];
        yield 'zero open seconds'     => [['openSeconds' => 0]];
        yield 'negative window'       => [['windowSeconds' => -1]];
    }

    // ---------------------------------------------------------------------------------------------
    // The breaker must never take the app down
    // ---------------------------------------------------------------------------------------------

    public function testABrokenStoreMakesTheBreakerActAsClosed(): void
    {
        $breaker = new CircuitBreaker(self::NAME, $this->throwingStore(), failureThreshold: 1);

        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertTrue($breaker->allowRequest());
        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertSame(
            1,
            substr_count($this->log(), '[CIRCUIT] test-dep state'),
            'Store errors are logged once per process, not on every call.'
        );
    }

    /**
     * @param array<string, mixed> $record
     */
    #[DataProvider('corruptRecords')]
    public function testACorruptRecordIsTreatedAsClosed(array $record): void
    {
        $this->store->save(self::NAME, $record);

        $breaker = $this->breaker();

        self::assertSame(CircuitState::Closed, $breaker->state());
        self::assertTrue($breaker->allowRequest());
    }

    public static function corruptRecords(): iterable
    {
        yield 'unknown state'      => [['state' => 'exploded', 'failures' => 9, 'opened_at' => 0.0, 'last_failure_at' => 0.0]];
        yield 'missing failures'   => [['state' => 'open', 'opened_at' => 0.0, 'last_failure_at' => 0.0]];
        yield 'string timestamp'   => [['state' => 'open', 'failures' => 9, 'opened_at' => 'now', 'last_failure_at' => 0.0]];
        yield 'empty record'       => [[]];
    }

    // ---------------------------------------------------------------------------------------------
    // FileCircuitBreakerStore (shared between Apache workers)
    // ---------------------------------------------------------------------------------------------

    public function testFileStoreSharesStateBetweenStoreInstances(): void
    {
        $dir = $this->tempDir();
        $writer = new CircuitBreaker(self::NAME, new FileCircuitBreakerStore($dir), failureThreshold: 3);
        $reader = new CircuitBreaker(self::NAME, new FileCircuitBreakerStore($dir), failureThreshold: 3);

        $this->fail3($writer);

        self::assertSame(CircuitState::Open, $reader->state());
        self::assertFalse($reader->allowRequest());
    }

    public function testFileStoreCreatesTheDirectoryAndLeavesNoTempFiles(): void
    {
        $dir = $this->tempDir() . DIRECTORY_SEPARATOR . 'nested';
        $this->tempDirs[] = $dir;
        $store = new FileCircuitBreakerStore($dir);

        $store->save(self::NAME, ['state' => 'closed', 'failures' => 1, 'opened_at' => 0.0, 'last_failure_at' => 1.5]);
        $store->save(self::NAME, ['state' => 'closed', 'failures' => 2, 'opened_at' => 0.0, 'last_failure_at' => 2.5]);

        self::assertDirectoryExists($dir);
        self::assertSame([self::NAME . '.json'], array_map('basename', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []));
        self::assertSame(2, $store->load(self::NAME)['failures']);
    }

    public function testFileStoreTreatsACorruptFileAsMissing(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . DIRECTORY_SEPARATOR . self::NAME . '.json', '{not json');

        self::assertNull((new FileCircuitBreakerStore($dir))->load(self::NAME));
        self::assertSame(
            CircuitState::Closed,
            (new CircuitBreaker(self::NAME, new FileCircuitBreakerStore($dir)))->state()
        );
    }

    public function testFileStoreProbeIsExclusiveUntilReleased(): void
    {
        $dir = $this->tempDir();
        $a = new FileCircuitBreakerStore($dir);
        $b = new FileCircuitBreakerStore($dir);

        self::assertTrue($a->claimProbe(self::NAME, 30));
        self::assertFalse($b->claimProbe(self::NAME, 30));

        $a->releaseProbe(self::NAME);

        self::assertTrue($b->claimProbe(self::NAME, 30));
    }

    public function testFileStoreExpiresAProbeWhoseProcessDied(): void
    {
        $dir = $this->tempDir();
        $store = new FileCircuitBreakerStore($dir);

        self::assertTrue($store->claimProbe(self::NAME, 30));
        touch($dir . DIRECTORY_SEPARATOR . self::NAME . '.probe', time() - 31); // probe never reported back
        clearstatcache();

        self::assertTrue((new FileCircuitBreakerStore($dir))->claimProbe(self::NAME, 30));
    }

    public function testFileStoreRejectsAnEmptyDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FileCircuitBreakerStore('');
    }

    // ---------------------------------------------------------------------------------------------
    // CircuitBreaker::for() - environment configuration
    // ---------------------------------------------------------------------------------------------

    public function testForReadsDefaultsAndReturnsOneSharedInstance(): void
    {
        $this->env(['CIRCUIT_BREAKER_STORE' => 'memory']);

        $breaker = CircuitBreaker::for(self::NAME);
        $snapshot = $breaker->snapshot();

        self::assertSame($breaker, CircuitBreaker::for(self::NAME));
        self::assertTrue($snapshot['enabled']);
        self::assertSame(5, $snapshot['failure_threshold']);
        self::assertSame(30, $snapshot['open_seconds']);
        self::assertSame(60, $snapshot['window_seconds']);
        self::assertInstanceOf(MemoryCircuitBreakerStore::class, CircuitBreaker::sharedStore());
    }

    public function testForPerBreakerOverrideBeatsTheGlobalSetting(): void
    {
        $this->env([
            'CIRCUIT_BREAKER_STORE'                      => 'memory',
            'CIRCUIT_BREAKER_FAILURE_THRESHOLD'          => '7',
            'CIRCUIT_BREAKER_OPEN_SECONDS'               => '45',
            'CIRCUIT_BREAKER_TEST_DEP_OPEN_SECONDS'      => '10',
        ]);

        $snapshot = CircuitBreaker::for(self::NAME)->snapshot();

        self::assertSame(7, $snapshot['failure_threshold'], 'Global value applies when there is no override.');
        self::assertSame(10, $snapshot['open_seconds'], 'CIRCUIT_BREAKER_TEST_DEP_OPEN_SECONDS wins.');
    }

    public function testForFallsBackToTheDefaultForAnInvalidValueAndLogsIt(): void
    {
        $this->env([
            'CIRCUIT_BREAKER_STORE'             => 'memory',
            'CIRCUIT_BREAKER_FAILURE_THRESHOLD' => 'lots',
            'CIRCUIT_BREAKER_OPEN_SECONDS'      => '0',
        ]);

        $snapshot = CircuitBreaker::for(self::NAME)->snapshot();

        self::assertSame(5, $snapshot['failure_threshold']);
        self::assertSame(30, $snapshot['open_seconds']);
        self::assertStringContainsString('CIRCUIT_BREAKER_FAILURE_THRESHOLD must be an integer >= 1', $this->log());
    }

    public function testForCanBeDisabledFromTheEnvironment(): void
    {
        $this->env(['CIRCUIT_BREAKER_STORE' => 'memory', 'CIRCUIT_BREAKER_ENABLED' => 'false']);

        self::assertFalse(CircuitBreaker::for(self::NAME)->snapshot()['enabled']);
    }

    public function testSharedStoreUsesTheConfiguredDirectory(): void
    {
        $dir = $this->tempDir();
        $this->env(['CIRCUIT_BREAKER_STORE' => 'file', 'CIRCUIT_BREAKER_DIR' => $dir]);

        $breaker = CircuitBreaker::for(self::NAME);
        $breaker->recordFailure();

        self::assertInstanceOf(FileCircuitBreakerStore::class, CircuitBreaker::sharedStore());
        self::assertFileExists($dir . DIRECTORY_SEPARATOR . self::NAME . '.json');
    }

    // ---------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------

    private function breaker(int $threshold = 5, int $open = 30, int $window = 60): CircuitBreaker
    {
        $this->captureErrorLog();

        return new CircuitBreaker(self::NAME, $this->store, $threshold, $open, $window);
    }

    /**
     * Redirects error_log() to $this->logFile for the rest of the test.
     *
     * Must run INSIDE the test method, not in setUp(): PHPUnit 12 starts its own error_log capture in
     * runTest(), after setUp(), and that capture would replace a redirect made earlier (our file stayed
     * empty). PHPUnit's stopErrorLogCapture() restores the original target when the test ends.
     * Idempotent; every helper that creates a breaker calls it.
     */
    private function captureErrorLog(): void
    {
        if ($this->previousErrorLog === null) {
            $this->previousErrorLog = ini_set('error_log', $this->logFile);
        }
    }

    private function fail3(CircuitBreaker $breaker): void
    {
        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordFailure();
    }

    /** Simulates $seconds passing by moving a timestamp in the shared record back. */
    private function travel(string $field, float $seconds): void
    {
        $record = $this->store->load(self::NAME);
        self::assertIsArray($record, 'Nothing stored yet to time-travel.');

        $record[$field] -= $seconds;
        $this->store->save(self::NAME, $record);
    }

    private function log(): string
    {
        self::assertNotNull($this->previousErrorLog, 'captureErrorLog() must run before the code under test logs.');
        self::assertSame($this->logFile, ini_get('error_log'), 'error_log() is not redirected to the test log file.');

        return (string) file_get_contents($this->logFile);
    }

    /**
     * Sets exactly these CIRCUIT_BREAKER_* variables (all others unset, including values from .env).
     *
     * @param array<string, string> $values
     */
    private function env(array $values): void
    {
        $this->captureErrorLog();

        foreach (self::ENV_KEYS as $key) {
            putenv(isset($values[$key]) ? $key . '=' . $values[$key] : $key);
        }
        self::resetSharedState();
    }

    private function tempDir(): string
    {
        $this->captureErrorLog();

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcare-cb-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /** CircuitBreaker::for() caches instances and the store per process; tests need a clean slate. */
    private static function resetSharedState(): void
    {
        (new ReflectionProperty(CircuitBreaker::class, 'instances'))->setValue(null, []);
        (new ReflectionProperty(CircuitBreaker::class, 'sharedStore'))->setValue(null, null);
    }

    /** Memory store that counts writes. */
    private function countingStore(): CircuitBreakerStore
    {
        $this->captureErrorLog();

        return new class () implements CircuitBreakerStore {
            public int $saves = 0;
            private MemoryCircuitBreakerStore $inner;

            public function __construct()
            {
                $this->inner = new MemoryCircuitBreakerStore();
            }

            public function load(string $name): ?array
            {
                return $this->inner->load($name);
            }

            public function save(string $name, array $record): void
            {
                $this->saves++;
                $this->inner->save($name, $record);
            }

            public function claimProbe(string $name, int $ttlSeconds): bool
            {
                return $this->inner->claimProbe($name, $ttlSeconds);
            }

            public function releaseProbe(string $name): void
            {
                $this->inner->releaseProbe($name);
            }
        };
    }

    /** Store whose every operation fails (unwritable directory, full disk, ...). */
    private function throwingStore(): CircuitBreakerStore
    {
        $this->captureErrorLog();

        return new class () implements CircuitBreakerStore {
            public function load(string $name): ?array
            {
                throw new LogicException('store down');
            }

            public function save(string $name, array $record): void
            {
                throw new LogicException('store down');
            }

            public function claimProbe(string $name, int $ttlSeconds): bool
            {
                throw new LogicException('store down');
            }

            public function releaseProbe(string $name): void
            {
                throw new LogicException('store down');
            }
        };
    }
}
