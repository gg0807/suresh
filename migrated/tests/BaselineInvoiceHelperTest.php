<?php

declare(strict_types=1);

namespace MedCare\Tests;

use ArgumentCountError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;

/**
 * Baseline (characterisation) tests for calculate_invoice_total() in includes/helpers.php.
 *
 * Purpose: pin the CURRENT behaviour before any PHP 8 compatibility fix, so a pure
 * compatibility change (e.g. reordering/typing parameters) cannot silently change totals.
 *
 * MED-103 note: the current formula taxes the amount BEFORE insurance is deducted and allows
 * a negative total_due. The ticket says Finance must confirm the policy before this changes,
 * so those cases are pinned as-is and tagged #[Group('MED-103')]. When the business fix is
 * approved, update those expectations in the same commit as the formula change.
 *
 * No database access. No PII.
 */
#[Group('baseline')]
final class BaselineInvoiceHelperTest extends TestCase
{
    private const DELTA = 0.0001; // well below one cent

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/helpers.php';
    }

    public function testReturnsTheFiveTotalsKeysInOrder(): void
    {
        $result = calculate_invoice_total(0, 100.00);

        self::assertSame(
            ['subtotal', 'discount_amount', 'insurance_coverage', 'tax_amount', 'total_due'],
            array_keys($result)
        );
        foreach ($result as $key => $value) {
            self::assertIsFloat($value, "$key should be a float (round() result)");
        }
    }

    /**
     * @param array{subtotal: float, discount_amount: float, insurance_coverage: float, tax_amount: float, total_due: float} $expected
     */
    #[DataProvider('baselineCases')]
    public function testBaselineTotals(
        float $discountPercent,
        float $subtotal,
        float $insuranceCoverage,
        ?float $taxRate,
        array $expected
    ): void {
        $result = $taxRate === null
            ? calculate_invoice_total($discountPercent, $subtotal, $insuranceCoverage)
            : calculate_invoice_total($discountPercent, $subtotal, $insuranceCoverage, $taxRate);

        foreach ($expected as $key => $value) {
            self::assertEqualsWithDelta($value, $result[$key], self::DELTA, "Mismatch on '$key'");
        }
    }

    /**
     * [discount %, subtotal, insurance, tax rate (null = default TAX_RATE), expected]
     */
    public static function baselineCases(): iterable
    {
        yield 'no discount, no insurance, default 9% GST' => [
            0.0, 100.00, 0.0, null,
            ['subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 9.00, 'total_due' => 109.00],
        ];
        yield 'discount only' => [
            10.0, 200.00, 0.0, null,
            ['subtotal' => 200.00, 'discount_amount' => 20.00, 'insurance_coverage' => 0.00, 'tax_amount' => 16.20, 'total_due' => 196.20],
        ];
        yield 'cents subtotal, tax rounded to 2dp' => [
            0.0, 19.99, 0.0, null,
            ['subtotal' => 19.99, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 1.80, 'total_due' => 21.79],
        ];
        yield 'explicit zero tax rate' => [
            0.0, 50.00, 0.0, 0.0,
            ['subtotal' => 50.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 0.00, 'total_due' => 50.00],
        ];
        yield 'explicit custom tax rate' => [
            0.0, 100.00, 0.0, 0.07,
            ['subtotal' => 100.00, 'discount_amount' => 0.00, 'insurance_coverage' => 0.00, 'tax_amount' => 7.00, 'total_due' => 107.00],
        ];
        // MED-103 (pinned, pending Finance): tax computed on discounted subtotal BEFORE insurance.
        yield 'MED-103: discount + insurance, tax before insurance' => [
            10.0, 80.00, 20.00, null,
            ['subtotal' => 80.00, 'discount_amount' => 8.00, 'insurance_coverage' => 20.00, 'tax_amount' => 6.48, 'total_due' => 58.48],
        ];
        yield 'MED-103: insurance only, tax before insurance' => [
            0.0, 60.00, 30.00, null,
            ['subtotal' => 60.00, 'discount_amount' => 0.00, 'insurance_coverage' => 30.00, 'tax_amount' => 5.40, 'total_due' => 35.40],
        ];
        // MED-103 (pinned, pending Finance): no guard against negative total_due.
        yield 'MED-103: insurance exceeds subtotal gives negative total' => [
            0.0, 50.00, 100.00, null,
            ['subtotal' => 50.00, 'discount_amount' => 0.00, 'insurance_coverage' => 100.00, 'tax_amount' => 4.50, 'total_due' => -45.50],
        ];
        yield 'MED-103: 100% discount plus insurance gives negative total' => [
            100.0, 80.00, 20.00, null,
            ['subtotal' => 80.00, 'discount_amount' => 80.00, 'insurance_coverage' => 20.00, 'tax_amount' => 0.00, 'total_due' => -20.00],
        ];
    }

    /**
     * Seeded invoices in database/seed_php8_tables.sql were stored with tax computed AFTER
     * insurance. The current helper taxes BEFORE insurance, so it disagrees with them.
     * This pins that discrepancy as evidence for the MED-103 clarification question.
     */
    #[Group('MED-103')]
    #[DataProvider('seededInvoicesWithInsurance')]
    public function testCurrentFormulaDisagreesWithSeededInvoicesThatHaveInsurance(
        float $discountPercent,
        float $subtotal,
        float $insuranceCoverage,
        float $storedTax,
        float $storedTotal,
        float $currentTax,
        float $currentTotal
    ): void {
        $result = calculate_invoice_total($discountPercent, $subtotal, $insuranceCoverage);

        self::assertEqualsWithDelta($currentTax, $result['tax_amount'], self::DELTA);
        self::assertEqualsWithDelta($currentTotal, $result['total_due'], self::DELTA);
        self::assertNotEqualsWithDelta($storedTax, $result['tax_amount'], self::DELTA);
        self::assertNotEqualsWithDelta($storedTotal, $result['total_due'], self::DELTA);
    }

    /**
     * [discount %, subtotal, insurance, stored tax, stored total, current tax, current total]
     */
    public static function seededInvoicesWithInsurance(): iterable
    {
        yield 'INV-2026-0001' => [10.0, 80.00, 20.00, 4.68, 56.68, 6.48, 58.48];
        yield 'INV-2026-0002' => [0.0, 60.00, 30.00, 2.70, 32.70, 5.40, 35.40];
        yield 'INV-2026-0004' => [0.0, 110.00, 50.00, 5.40, 65.40, 9.90, 69.90];
    }

    public function testDefaultTaxRateIsTheGstConstant(): void
    {
        self::assertSame(0.09, TAX_RATE);

        $taxParam = (new ReflectionFunction('calculate_invoice_total'))->getParameters()[3];
        self::assertSame('tax_rate', $taxParam->getName());
        self::assertSame('TAX_RATE', $taxParam->getDefaultValueConstantName());
    }

    /**
     * PHP 8.0+: an optional parameter declared before a required one is implicitly required
     * (and emits a compile-time deprecation). Pins the signature the PHP 8 fix must replace.
     */
    public function testDiscountPercentIsImplicitlyRequiredOnPhp8(): void
    {
        $fn = new ReflectionFunction('calculate_invoice_total');

        self::assertSame(2, $fn->getNumberOfRequiredParameters());
        self::assertSame('discount_percent', $fn->getParameters()[0]->getName());
        self::assertFalse($fn->getParameters()[0]->isOptional());
    }

    public function testCallingWithOnlyOneArgumentThrowsArgumentCountError(): void
    {
        $this->expectException(ArgumentCountError::class);

        calculate_invoice_total(100.00);
    }
}
