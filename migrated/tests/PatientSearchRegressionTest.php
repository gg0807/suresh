<?php

declare(strict_types=1);

namespace MedCare\Tests;

use MedCare\Tests\Support\DatabaseUnavailable;
use MedCare\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * MED-101 regression tests: patient search must never leak other tenants' patients,
 * and the status filter must behave strictly (no PHP 8 loose-comparison regression).
 *
 * Isolation: every test runs inside a transaction on the test PDO connection, inserts
 * two brand-new tenants plus synthetic patients mirroring the ticket data, and rolls
 * everything back in tearDown(). Existing seed rows are never modified, and assertions
 * are scoped to the fresh tenant ids, so pre-existing data cannot mask or fake a result.
 *
 * Target contract (PHP 8.3 migration of classes/PatientManager.php):
 *     new \PatientManager(int $tenantId, ?PDO $pdo = null)
 *     ->searchPatients(?string $keyword = '', ?string $status = ''): array
 * Rows contain at least: tenant_id, mrn, first_name, last_name, status, full_name.
 *
 * No national_id, phone, address or card data is inserted or printed.
 */
#[Group('regression')]
#[Group('MED-101')]
final class PatientSearchRegressionTest extends TestCase
{
    /** [tenant key, mrn, first_name, last_name, status] - synthetic, from the MED-101 ticket */
    private const PATIENTS = [
        ['sunrise', 'MRN-1001', 'Daniel',  'Chua',  'active'],
        ['sunrise', 'MRN-1002', 'Siti',    'Nadia', 'active'],
        ['sunrise', 'MRN-1003', 'Raymond', 'Koh',   'pending'],
        ['sunrise', 'MRN-1004', 'Grace',   'Wong',  'inactive'],
        ['harbor',  'MRN-2001', 'Liam',    'Chua',  'active'],
        ['harbor',  'MRN-2002', 'Farah',   'Aziz',  'pending'],
    ];

    /** All Sunrise patients ordered by last_name, first_name: Chua, Koh, Nadia, Wong */
    private const SUNRISE_ALL_ORDERED = ['MRN-1001', 'MRN-1003', 'MRN-1002', 'MRN-1004'];

    private PDO $pdo;

    /** @var array{sunrise: int, harbor: int} */
    private array $tenantIds;

    protected function setUp(): void
    {
        try {
            $this->pdo = TestDatabase::connect();
        } catch (DatabaseUnavailable $e) {
            self::markTestSkipped('MED-101 regression needs the isolated test DB: ' . $e->getMessage());
        }

        $this->pdo->beginTransaction();

        $this->tenantIds = [
            'sunrise' => $this->insertTenant('Sunrise Family Clinic (test fixture)'),
            'harbor'  => $this->insertTenant('Harborview Medical Centre (test fixture)'),
        ];

        $insert = $this->pdo->prepare(
            'INSERT INTO patients (tenant_id, mrn, first_name, last_name, status) VALUES (?, ?, ?, ?, ?)'
        );
        foreach (self::PATIENTS as [$tenantKey, $mrn, $first, $last, $status]) {
            $insert->execute([$this->tenantIds[$tenantKey], $mrn, $first, $last, $status]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    // ---------------------------------------------------------------------
    // Acceptance criteria from MED-101
    // ---------------------------------------------------------------------

    public function testSearchingChuaAsSunriseReturnsOnlyItsOwnPatient(): void
    {
        $rows = $this->search('sunrise', 'Chua');

        self::assertSame(['MRN-1001'], array_column($rows, 'mrn'));
    }

    public function testPendingFilterAsSunriseReturnsOnlyRaymondKoh(): void
    {
        $rows = $this->search('sunrise', '', 'pending');

        self::assertSame(['MRN-1003'], array_column($rows, 'mrn'));
        self::assertSame(['pending'], array_values(array_unique(array_column($rows, 'status'))));
    }

    #[DataProvider('allStatusesSentinels')]
    public function testLegacyAllStatusesValuesReturnEveryStatusForTheTenant(string $status): void
    {
        $rows = $this->search('sunrise', '', $status);

        self::assertSame(self::SUNRISE_ALL_ORDERED, array_column($rows, 'mrn'));
    }

    public static function allStatusesSentinels(): iterable
    {
        yield 'empty string' => [''];
        yield 'legacy bookmark "0"' => ['0'];
    }

    public function testDefaultArgumentsReturnEveryStatusForTheTenant(): void
    {
        $rows = $this->managerFor('sunrise')->searchPatients();

        self::assertSame(self::SUNRISE_ALL_ORDERED, array_column($rows, 'mrn'));
    }

    // ---------------------------------------------------------------------
    // Extra isolation cases (from MED-101-fixing-output.md section 5)
    // ---------------------------------------------------------------------

    public function testOtherTenantSearchingChuaSeesOnlyItsOwnPatient(): void
    {
        $rows = $this->search('harbor', 'Chua');

        self::assertSame(['MRN-2001'], array_column($rows, 'mrn'));
    }

    public function testSearchingAnotherTenantsMrnReturnsNothing(): void
    {
        self::assertSame([], $this->search('sunrise', 'MRN-2001'));
    }

    public function testKeywordAndStatusAreBothApplied(): void
    {
        // Daniel Chua is active, not pending.
        self::assertSame([], $this->search('sunrise', 'Chua', 'pending'));
    }

    public function testKeywordIsTreatedAsDataNotSql(): void
    {
        self::assertSame([], $this->search('sunrise', "' OR '1'='1"));
        self::assertSame([], $this->search('sunrise', "x' OR tenant_id <> '0"));
    }

    /**
     * Asserts the exact result set, not just "every row that came back". A loop-only check makes
     * no assertions when the result is empty, so a search that wrongly returned nothing (or a probe
     * that should return nothing) passed as "risky" without proving anything.
     *
     * @param list<string> $expectedMrns Sunrise MRNs in ORDER BY last_name, first_name order.
     */
    #[DataProvider('crossTenantProbes')]
    public function testEveryReturnedRowBelongsToTheCallingTenant(string $keyword, string $status, array $expectedMrns): void
    {
        $sunriseId = $this->tenantIds['sunrise'];
        $rows = $this->search('sunrise', $keyword, $status);

        // Tenant check first, so a leak is reported as a leak rather than as an MRN-list mismatch.
        self::assertSame(
            array_fill(0, count($rows), $sunriseId),
            array_map(static fn (array $row): int => (int) $row['tenant_id'], $rows),
            sprintf('Rows leaked into tenant %d: %s', $sunriseId, implode(', ', array_column($rows, 'mrn')))
        );

        self::assertSame($expectedMrns, array_column($rows, 'mrn'));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function crossTenantProbes(): iterable
    {
        yield 'surname shared across tenants'   => ['Chua', '', ['MRN-1001']];
        yield 'lower-case surname'               => ['chua', '', ['MRN-1001']];
        yield 'other tenant first name'          => ['Liam', '', []];
        yield 'other tenant MRN'                 => ['MRN-2001', '', []];
        yield 'other tenant pending patient'     => ['Farah', 'pending', []];
        yield 'LIKE wildcard %'                  => ['%', '', self::SUNRISE_ALL_ORDERED];
        yield 'LIKE wildcard _'                  => ['_', '', self::SUNRISE_ALL_ORDERED];
        yield 'wildcard with pending'            => ['%', 'pending', ['MRN-1003']];
        yield 'injection attempt'                => ["Chua%' OR tenant_id <> '0", '', []];
        yield 'no keyword, pending'              => ['', 'pending', ['MRN-1003']];
        yield 'no keyword, all statuses'         => ['', '', self::SUNRISE_ALL_ORDERED];
    }

    // ---------------------------------------------------------------------
    // Output shape
    // ---------------------------------------------------------------------

    public function testRowsIncludeFullNameAndNeverNationalId(): void
    {
        $rows = $this->search('sunrise', 'Daniel');

        self::assertCount(1, $rows);
        self::assertSame('Daniel Chua', $rows[0]['full_name']);
        self::assertArrayNotHasKey('national_id', $rows[0], 'Search results must not expose national_id (PII).');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function search(string $tenantKey, string $keyword, string $status = ''): array
    {
        return $this->managerFor($tenantKey)->searchPatients($keyword, $status);
    }

    private function managerFor(string $tenantKey): \PatientManager
    {
        if ((new ReflectionClass(\PatientManager::class))->getConstructor() === null) {
            self::fail(
                'PatientManager has no __construct(): the PHP 4-style constructor is ignored on PHP 8, '
                . 'so tenant_id is never set. Migrate classes/PatientManager.php to '
                . '__construct(int $tenantId, ?PDO $pdo = null) with PDO prepared statements.'
            );
        }

        return new \PatientManager($this->tenantIds[$tenantKey], $this->pdo);
    }

    private function insertTenant(string $clinicName): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tenants (clinic_code, clinic_name, is_active) VALUES (?, ?, 1)'
        );
        $stmt->execute(['TEST-' . strtoupper(bin2hex(random_bytes(5))), $clinicName]);

        return (int) $this->pdo->lastInsertId();
    }
}
