<?php

namespace Modules\Purchase\Tests\Unit;

use InvalidArgumentException;
use Modules\Purchase\Services\PurchaseLinePricingCalculator;
use PHPUnit\Framework\TestCase;

class PurchaseLinePricingCalculatorTest extends TestCase
{
    private PurchaseLinePricingCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new PurchaseLinePricingCalculator();
    }

    public function test_forward_unit_price_qty_three_2185000_yields_6555000(): void
    {
        $result = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 3,
            enteredUnitPrice: 2185000,
            conversionFactor: 1,
            discountType: 'fixed',
            enteredDiscountInput: 0,
            taxRatePercent: 0,
            isTaxIncluded: false,
            pricingSource: PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE,
        );

        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_UNIT_PRICE, $result->pricingSource);
        $this->assertSame(2185000.0, $result->enteredUnitPrice);
        $this->assertSame(2185000.0, $result->canonicalUnitPrice);
        $this->assertSame(6555000.0, $result->subTotal);
        $this->assertSame(6555000.0, $result->subTotalBeforeTax);
        $this->assertSame(0.0, $result->productTaxAmount);
    }

    public function test_reverse_line_total_qty_three_6555000_yields_2185000(): void
    {
        $result = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 3,
            manualLineTotal: 6555000,
            conversionFactor: 1,
            discountType: 'fixed',
            enteredDiscountInput: 0,
            taxRatePercent: 0,
            isTaxIncluded: false,
        );

        $this->assertSame(PurchaseLinePricingCalculator::INTENT_MANUAL_LINE_TOTAL, $result->pricingSource);
        $this->assertSame(2185000.0, $result->enteredUnitPrice);
        $this->assertSame(2185000.0, $result->canonicalUnitPrice);
        $this->assertSame(6555000.0, $result->subTotal);
        $this->assertSame(6555000.0, $result->subTotalBeforeTax);
        $this->assertSame(0.0, $result->productTaxAmount);
    }

    public function test_tax_inclusive_forward_and_reverse_do_not_double_tax(): void
    {
        $forward = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 1,
            enteredUnitPrice: 111,
            taxRatePercent: 11,
            isTaxIncluded: true,
        );

        $this->assertSame(111.0, $forward->subTotal);
        $this->assertSame(100.0, $forward->subTotalBeforeTax);
        $this->assertSame(11.0, $forward->productTaxAmount);

        $reverse = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 1,
            manualLineTotal: 111,
            taxRatePercent: 11,
            isTaxIncluded: true,
        );

        $this->assertSame(111.0, $reverse->enteredUnitPrice);
        $this->assertSame(111.0, $reverse->subTotal);
        $this->assertSame(100.0, $reverse->subTotalBeforeTax);
        $this->assertSame(11.0, $reverse->productTaxAmount);
    }

    public function test_tax_exclusive_forward_and_reverse(): void
    {
        $forward = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 1,
            enteredUnitPrice: 100,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );

        $this->assertSame(111.0, $forward->subTotal);
        $this->assertSame(100.0, $forward->subTotalBeforeTax);
        $this->assertSame(11.0, $forward->productTaxAmount);

        $reverse = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 1,
            manualLineTotal: 111,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );

        $this->assertSame(100.0, $reverse->enteredUnitPrice);
        $this->assertSame(111.0, $reverse->subTotal);
        $this->assertSame(100.0, $reverse->subTotalBeforeTax);
        $this->assertSame(11.0, $reverse->productTaxAmount);
    }

    public function test_fixed_and_percentage_discounts_in_both_directions(): void
    {
        // Exclusive 11% tax, fixed discount 100 per unit, qty 1, price 1100 -> net 1000 -> total 1110
        $fixedForward = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 1,
            enteredUnitPrice: 1100,
            discountType: 'fixed',
            enteredDiscountInput: 100,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(1110.0, $fixedForward->subTotal);
        $this->assertSame(100.0, $fixedForward->enteredDiscountInput);
        $this->assertSame(100.0, $fixedForward->canonicalDiscountAmount);

        $fixedReverse = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 1,
            manualLineTotal: 1110,
            discountType: 'fixed',
            enteredDiscountInput: 100,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(1100.0, $fixedReverse->enteredUnitPrice);
        $this->assertSame(1110.0, $fixedReverse->subTotal);

        // Exclusive 11% tax, 10% discount, qty 1, price 1000 -> net 900 -> total 999
        $pctForward = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 1,
            enteredUnitPrice: 1000,
            discountType: 'percentage',
            enteredDiscountInput: 10,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(999.0, $pctForward->subTotal);
        $this->assertSame(10.0, $pctForward->enteredDiscountInput);
        $this->assertSame(100.0, $pctForward->enteredDiscountCurrency);
        $this->assertSame(100.0, $pctForward->canonicalDiscountAmount);

        $pctReverse = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 1,
            manualLineTotal: 999,
            discountType: 'percentage',
            enteredDiscountInput: 10,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(1000.0, $pctReverse->enteredUnitPrice);
        $this->assertSame(999.0, $pctReverse->subTotal);
        $this->assertSame(10.0, $pctReverse->enteredDiscountInput);
        $this->assertSame(100.0, $pctReverse->canonicalDiscountAmount);
    }

    public function test_zero_price_zero_total_and_100_percent_discount(): void
    {
        $zeroPrice = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 3,
            enteredUnitPrice: 0,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(0.0, $zeroPrice->subTotal);
        $this->assertSame(0.0, $zeroPrice->productTaxAmount);

        $fullDiscountZeroTotal = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 2,
            manualLineTotal: 0,
            discountType: 'percentage',
            enteredDiscountInput: 100,
            taxRatePercent: 11,
            isTaxIncluded: false,
        );
        $this->assertSame(0.0, $fullDiscountZeroTotal->enteredUnitPrice);
        $this->assertSame(0.0, $fullDiscountZeroTotal->subTotal);
        $this->assertTrue($fullDiscountZeroTotal->isDiscountCapped);

        $this->expectException(InvalidArgumentException::class);
        $this->calculator->calculateFromLineTotal(
            enteredQuantity: 2,
            manualLineTotal: 100,
            discountType: 'percentage',
            enteredDiscountInput: 100,
            taxRatePercent: 0,
            isTaxIncluded: false,
        );
    }

    public function test_non_divisible_manual_total_and_fractional_quantity_and_uom_conversion(): void
    {
        $nonDivisible = $this->calculator->calculateFromLineTotal(
            enteredQuantity: 3,
            manualLineTotal: 100000,
        );
        $this->assertSame(33333.33, $nonDivisible->enteredUnitPrice);
        $this->assertSame(33333.33, $nonDivisible->canonicalUnitPrice);
        $this->assertSame(100000.0, $nonDivisible->subTotal);

        $fractional = $this->calculator->calculateFromLineTotal(
            enteredQuantity: '0.500',
            manualLineTotal: 100000,
        );
        $this->assertSame(200000.0, $fractional->enteredUnitPrice);
        $this->assertSame(100000.0, $fractional->subTotal);
        $this->assertSame(0.5, $fractional->enteredQuantity);

        $converted = $this->calculator->calculateFromUnitPrice(
            enteredQuantity: 2,
            enteredUnitPrice: 60000,
            conversionFactor: 24,
            discountType: 'fixed',
            enteredDiscountInput: 5000,
        );
        $this->assertSame(48.0, $converted->canonicalQuantity);
        $this->assertSame(2500.0, $converted->canonicalUnitPrice);
        $this->assertSame(208.33, $converted->canonicalDiscountAmount);
        $this->assertSame(110000.0, $converted->subTotal);
    }

    public function test_localized_number_parsing_and_validation_rejections(): void
    {
        $this->assertSame('2185000', $this->calculator->parseLocalizedNumber('2.185.000'));
        $this->assertSame('2185000.50', $this->calculator->parseLocalizedNumber('2.185.000,50'));
        $this->assertSame('1000.50', $this->calculator->parseLocalizedNumber('1000,50'));
        $this->assertSame('1000', $this->calculator->parseLocalizedNumber('1.000'));
        $this->assertSame('0.500', $this->calculator->parseLocalizedNumber('0.500'));
        $this->assertSame('33333.33', $this->calculator->parseLocalizedNumber('33333.33'));
        $this->assertNull($this->calculator->parseLocalizedNumber(''));
        $this->assertNull($this->calculator->parseLocalizedNumber('   '));
        $this->assertNull($this->calculator->parseLocalizedNumber('abc'));
        $this->assertNull($this->calculator->parseLocalizedNumber(NAN));
        $this->assertNull($this->calculator->parseLocalizedNumber(INF));
        $this->assertNull($this->calculator->parseLocalizedNumber('1..000'));
        $this->assertNull($this->calculator->parseLocalizedNumber('1,2,3'));

        $this->expectException(InvalidArgumentException::class);
        $this->calculator->calculateFromUnitPrice(enteredQuantity: 1, enteredUnitPrice: -10);
    }
}
