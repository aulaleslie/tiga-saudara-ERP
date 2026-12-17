<?php

namespace Modules\Pos\Tests\Feature;

use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosCheckoutSale;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Services\PosReturnSerialReplacementChainResolver;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Sale\Entities\Dispatch;
use Modules\Sale\Entities\DispatchDetail;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SaleDetails;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;

class POSReturnSerialFulfillmentContextTest extends PosTransactionFeatureTestCase
{
    private PosReturnSerialReplacementChainResolver $resolver;
    private Setting $settingA;
    private Location $locationA;
    private Setting $settingB;
    private Location $locationB;
    private $terminalA;
    private $user;
    private $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = app(PosReturnSerialReplacementChainResolver::class);
        $this->settingA = $this->createSetting('Owner A');
        [$this->terminalA, $this->locationA] = $this->createTerminalWithLocation($this->settingA);

        $this->settingB = $this->createSetting('Owner B');
        [, $this->locationB] = $this->createTerminalWithLocation($this->settingB);

        $this->user = $this->createUserForSetting($this->settingA, 'Lineage Tester', ['pos.access']);
        $this->session = $this->openSession($this->settingA, $this->terminalA, $this->user);
    }

    /** @test */
    public function it_resolves_cross_owner_replacement_to_generated_sale_and_distinguishes_reused_serial_occurrences(): void
    {
        $product = $this->createSerializedProduct($this->settingA);
        $serialA = $this->createSerial($product, $this->locationA, 'SN-A-001', ProductSerialNumber::STATUS_SOLD);
        $serialB = $this->createSerial($product, $this->locationB, 'SN-B-001', ProductSerialNumber::STATUS_SOLD);

        [$txn, $checkout, $saleA, $saleDetailA, $dispatchDetailA] = $this->createOriginalSale($product, $serialA);

        // Hop 1: A -> B (cross-owner to Setting B)
        $return1 = $this->createCompletedReplacementReturn($txn, $checkout, $this->settingA, now()->subHours(2));
        $line1 = $this->createReplacementLine($return1, $saleA, $saleDetailA, $dispatchDetailA, $product, $serialA, $serialB, $this->settingA, $this->locationA);
        [$saleB, $saleDetailB, $dispatchDetailB] = $this->createReplacementSaleAndDispatch($this->settingB, $this->locationB, $product, $serialB, $line1);

        $ctxAfterHop1 = $this->resolver->resolveCurrentFulfillmentContext(
            $serialA->id,
            $checkout->id,
            $txn->id,
            $dispatchDetailA->id
        );

        $this->assertSame($serialB->id, $ctxAfterHop1['serial_id']);
        $this->assertSame($saleB->id, $ctxAfterHop1['sale_id']);
        $this->assertSame($saleDetailB->id, $ctxAfterHop1['sale_detail_id']);
        $this->assertSame($dispatchDetailB->id, $ctxAfterHop1['dispatch_detail_id']);
        $this->assertSame($this->settingB->id, $ctxAfterHop1['setting_id']);
        $this->assertSame($this->locationB->id, $ctxAfterHop1['location_id']);
        $this->assertSame(1, $ctxAfterHop1['hop_count']);
        $this->assertSame([$line1->id], $ctxAfterHop1['history_line_ids']);

        // Hop 2: B -> A (back to Owner A)
        $return2 = $this->createCompletedReplacementReturn($txn, $checkout, $this->settingB, now()->subHour());
        $line2 = $this->createReplacementLine($return2, $saleB, $saleDetailB, $dispatchDetailB, $product, $serialB, $serialA, $this->settingB, $this->locationB);
        [$saleA2, $saleDetailA2, $dispatchDetailA2] = $this->createReplacementSaleAndDispatch($this->settingA, $this->locationA, $product, $serialA, $line2);

        $ctxAfterHop2 = $this->resolver->resolveCurrentFulfillmentContext(
            $serialA->id,
            $checkout->id,
            $txn->id,
            $dispatchDetailA->id
        );

        $this->assertSame($serialA->id, $ctxAfterHop2['serial_id']);
        $this->assertSame($saleA2->id, $ctxAfterHop2['sale_id']);
        $this->assertSame($saleDetailA2->id, $ctxAfterHop2['sale_detail_id']);
        $this->assertSame($dispatchDetailA2->id, $ctxAfterHop2['dispatch_detail_id']);
        $this->assertSame($this->settingA->id, $ctxAfterHop2['setting_id']);
        $this->assertSame($this->locationA->id, $ctxAfterHop2['location_id']);
        $this->assertSame(2, $ctxAfterHop2['hop_count']);
        $this->assertSame([$line1->id, $line2->id], $ctxAfterHop2['history_line_ids']);
    }

    /** @test */
    public function it_ignores_reversed_replacement_and_rejects_in_flight_ambiguous_unrelated_and_boundary_crossed_evidence(): void
    {
        $product = $this->createSerializedProduct($this->settingA);
        $serialA = $this->createSerial($product, $this->locationA, 'SN-A-002', ProductSerialNumber::STATUS_SOLD);
        $serialB = $this->createSerial($product, $this->locationB, 'SN-B-002', ProductSerialNumber::STATUS_SOLD);

        [$txn, $checkout, $saleA, $saleDetailA, $dispatchDetailA] = $this->createOriginalSale($product, $serialA);

        // Reversed return is ignored
        $reversedReturn = $this->createCompletedReplacementReturn($txn, $checkout, $this->settingA, now()->subHours(3), true);
        $this->createReplacementLine($reversedReturn, $saleA, $saleDetailA, $dispatchDetailA, $product, $serialA, $serialB, $this->settingA, $this->locationA);

        $ctxReversed = $this->resolver->resolveCurrentFulfillmentContext($serialA->id, $checkout->id, $txn->id, $dispatchDetailA->id);
        $this->assertSame($serialA->id, $ctxReversed['serial_id']);
        $this->assertSame($saleA->id, $ctxReversed['sale_id']);
        $this->assertSame(0, $ctxReversed['hop_count']);

        // In-flight replacement blocks
        $inFlight = PosReturn::create([
            'reference' => 'PR-INFLIGHT-' . uniqid(),
            'transaction_code' => $txn->code,
            'receipt_number' => $checkout->receipt_number,
            'pos_transaction_id' => $txn->id,
            'pos_checkout_id' => $checkout->id,
            'setting_id' => $this->settingA->id,
            'status' => PosReturn::STATUS_APPROVED,
            'approval_status' => 'APPROVED',
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-' . uniqid(),
            'total_amount' => 500000,
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'created_by' => $this->user->id,
        ]);
        $this->createReplacementLine($inFlight, $saleA, $saleDetailA, $dispatchDetailA, $product, $serialA, $serialB, $this->settingA, $this->locationA);

        try {
            $this->resolver->resolveCurrentFulfillmentContext($serialA->id, $checkout->id, $txn->id, $dispatchDetailA->id);
            $this->fail('Expected in-flight replacement to throw.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('component_replacement_in_flight', $e->getMessage());
        }
        $inFlight->update(['status' => PosReturn::STATUS_CANCELLED]);

        // Completed return with unrelated replacement dispatch serial throws
        $completedReturn = $this->createCompletedReplacementReturn($txn, $checkout, $this->settingA, now()->subHours(2));
        $line = $this->createReplacementLine($completedReturn, $saleA, $saleDetailA, $dispatchDetailA, $product, $serialA, $serialB, $this->settingA, $this->locationA);
        $wrongSerial = $this->createSerial($product, $this->locationB, 'SN-WRONG-002', ProductSerialNumber::STATUS_SOLD);
        [, , $wrongDispatch] = $this->createReplacementSaleAndDispatch($this->settingB, $this->locationB, $product, $wrongSerial, $line);

        try {
            $this->resolver->resolveCurrentFulfillmentContext($serialA->id, $checkout->id, $txn->id, $dispatchDetailA->id);
            $this->fail('Expected unrelated replacement dispatch to throw.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('unrelated_replacement_dispatch', $e->getMessage());
        }

        // Duplicate replacement dispatches for same line -> ambiguous
        $this->createReplacementSaleAndDispatch($this->settingB, $this->locationB, $product, $serialB, $line);
        try {
            $this->resolver->resolveCurrentFulfillmentContext($serialA->id, $checkout->id, $txn->id, $dispatchDetailA->id);
            $this->fail('Expected ambiguous replacement dispatches to throw.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('ambiguous_lineage', $e->getMessage());
        }
        $wrongDispatch->delete();

        // Acquisition boundary crossed on serialB -> throws
        $boundaryMock = \Mockery::mock(\Modules\Product\Services\SerialAcquisitionBoundaryService::class);
        $boundaryMock->shouldReceive('isOccurrenceAllowedByBoundary')
            ->once()
            ->andReturn(false);
        $this->app->instance(\Modules\Product\Services\SerialAcquisitionBoundaryService::class, $boundaryMock);

        try {
            $this->resolver->resolveCurrentFulfillmentContext($serialA->id, $checkout->id, $txn->id, $dispatchDetailA->id);
            $this->fail('Expected acquisition boundary violation to throw.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('acquisition_boundary_crossed', $e->getMessage());
        }
    }

    /** @test */
    public function it_does_not_block_an_unaffected_serial_when_a_sibling_serial_on_the_same_dispatch_is_in_flight(): void
    {
        $product = $this->createSerializedProduct($this->settingA);
        $serialA = $this->createSerial($product, $this->locationA, 'SN-SIB-A', ProductSerialNumber::STATUS_SOLD);
        $serialSibling = $this->createSerial($product, $this->locationA, 'SN-SIB-OTHER', ProductSerialNumber::STATUS_SOLD);
        $serialRepl = $this->createSerial($product, $this->locationB, 'SN-SIB-REPL', ProductSerialNumber::STATUS_ACTIVE);

        [$txn, $checkout, $saleA, $saleDetailA, $dispatchDetailA] = $this->createOriginalSale($product, $serialA);
        $dispatchDetailA->update([
            'dispatched_quantity' => 2,
            'serial_numbers' => json_encode([$serialA->serial_number, $serialSibling->serial_number]),
        ]);
        $serialSibling->update(['dispatch_detail_id' => $dispatchDetailA->id]);

        // Sibling serial has an in-flight replacement
        $inFlight = PosReturn::create([
            'reference' => 'PR-SIB-INFLIGHT-' . uniqid(),
            'transaction_code' => $txn->code,
            'receipt_number' => $checkout->receipt_number,
            'pos_transaction_id' => $txn->id,
            'pos_checkout_id' => $checkout->id,
            'setting_id' => $this->settingA->id,
            'status' => PosReturn::STATUS_APPROVED,
            'approval_status' => 'APPROVED',
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-' . uniqid(),
            'total_amount' => 500000,
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'created_by' => $this->user->id,
        ]);
        $this->createReplacementLine($inFlight, $saleA, $saleDetailA, $dispatchDetailA, $product, $serialSibling, $serialRepl, $this->settingA, $this->locationA);

        // Unaffected serialA resolves cleanly
        $ctx = $this->resolver->resolveProvenContextForReturnedSerial(
            $serialA->id,
            $dispatchDetailA->id,
            $checkout->id,
            $txn->id
        );

        $this->assertNotNull($ctx);
        $this->assertSame($serialA->id, $ctx['serial_id']);
        $this->assertSame($saleA->id, $ctx['sale_id']);
    }

    private function createSerializedProduct(Setting $setting): Product
    {
        return $this->createStockedProduct($setting, $this->locationA, [
            'product_name' => 'Serialized Unit ' . uniqid(),
            'product_code' => 'SER-' . uniqid(),
            'product_price' => 500000,
            'product_cost' => 300000,
            'has_serial_number' => true,
        ]);
    }

    private function createSerial(Product $product, Location $location, string $sn, string $status): ProductSerialNumber
    {
        return ProductSerialNumber::create([
            'product_id' => $product->id,
            'serial_number' => $sn . '-' . uniqid(),
            'status' => $status,
            'location_id' => $location->id,
        ]);
    }

    private function createOriginalSale(Product $product, ProductSerialNumber $serial): array
    {
        $txn = PosTransaction::create([
            'setting_id' => $this->settingA->id,
            'code' => 'TXN-' . uniqid(),
            'status' => PosTransaction::STATUS_COMPLETED,
            'created_by' => $this->user->id,
            'owner_user_id' => $this->user->id,
            'last_saved_by' => $this->user->id,
            'source_pos_session_id' => $this->session->id,
        ]);

        $checkout = PosCheckout::create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $txn->id,
            'pos_session_id' => $this->session->id,
            'terminal_id' => $this->terminalA->id,
            'cashier_user_id' => $this->user->id,
            'status' => PosCheckout::STATUS_POSTED,
            'grand_total' => 500000,
            'receipt_number' => 'RCP-' . uniqid(),
            'idempotency_key' => 'IDEM-' . uniqid(),
            'payload_hash' => 'HASH-' . uniqid(),
        ]);

        $sale = Sale::create([
            'setting_id' => $this->settingA->id,
            'customer_name' => 'Walk-in Customer',
            'total_amount' => 500000,
            'paid_amount' => 500000,
            'due_amount' => 0,
            'date' => now()->toDateString(),
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => 'PAID',
            'payment_method' => 'CASH',
            'reference' => 'SO-A-' . uniqid(),
        ]);

        PosCheckoutSale::create([
            'pos_checkout_id' => $checkout->id,
            'sale_id' => $sale->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'split_key' => $this->settingA->id . ':' . $this->locationA->id,
            'tax_bucket' => 'non_tax',
        ]);

        $saleDetail = SaleDetails::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 500000,
            'unit_price' => 500000,
            'sub_total' => 500000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $dispatch = Dispatch::create([
            'sale_id' => $sale->id,
            'dispatch_date' => now(),
            'status' => Dispatch::STATUS_APPROVED,
        ]);

        $dispatchDetail = DispatchDetail::create([
            'dispatch_id' => $dispatch->id,
            'sale_id' => $sale->id,
            'sale_detail_id' => $saleDetail->id,
            'product_id' => $product->id,
            'dispatched_quantity' => 1,
            'location_id' => $this->locationA->id,
            'serial_numbers' => json_encode([$serial->serial_number]),
        ]);

        $serial->update(['dispatch_detail_id' => $dispatchDetail->id]);

        return [$txn, $checkout, $sale, $saleDetail, $dispatchDetail];
    }

    private function createCompletedReplacementReturn(
        PosTransaction $txn,
        PosCheckout $checkout,
        Setting $setting,
        $approvedAt,
        bool $isReversed = false
    ): PosReturn {
        return PosReturn::create([
            'reference' => 'PR-' . uniqid(),
            'transaction_code' => $txn->code,
            'receipt_number' => $checkout->receipt_number,
            'pos_transaction_id' => $txn->id,
            'pos_checkout_id' => $checkout->id,
            'setting_id' => $setting->id,
            'status' => PosReturn::STATUS_COMPLETED,
            'approval_status' => 'APPROVED',
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-' . uniqid(),
            'total_amount' => 500000,
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'created_by' => $this->user->id,
            'approved_at' => $approvedAt,
            'is_reversed' => $isReversed,
        ]);
    }

    private function createReplacementLine(
        PosReturn $posReturn,
        Sale $sale,
        SaleDetails $saleDetail,
        DispatchDetail $dispatchDetail,
        Product $product,
        ProductSerialNumber $returnedSerial,
        ProductSerialNumber $replacementSerial,
        Setting $setting,
        Location $location
    ): PosReturnLine {
        return PosReturnLine::create([
            'pos_return_id' => $posReturn->id,
            'pos_checkout_sale_id' => 1,
            'sale_id' => $sale->id,
            'sale_detail_id' => $saleDetail->id,
            'dispatch_detail_id' => $dispatchDetail->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'unit_price' => 500000,
            'line_total' => 500000,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $returnedSerial->id,
            'replacement_serial_id' => $replacementSerial->id,
            'source_setting_id' => $setting->id,
            'source_location_id' => $location->id,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
        ]);
    }

    private function createReplacementSaleAndDispatch(
        Setting $setting,
        Location $location,
        Product $product,
        ProductSerialNumber $serial,
        PosReturnLine $returnLine
    ): array {
        $sale = Sale::create([
            'setting_id' => $setting->id,
            'customer_name' => 'Walk-in Customer',
            'total_amount' => 500000,
            'paid_amount' => 500000,
            'due_amount' => 0,
            'date' => now()->toDateString(),
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => 'PAID',
            'payment_method' => 'CASH',
            'reference' => 'SO-REPL-' . uniqid(),
        ]);

        $saleDetail = SaleDetails::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 500000,
            'unit_price' => 500000,
            'sub_total' => 500000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $dispatch = Dispatch::create([
            'sale_id' => $sale->id,
            'dispatch_date' => now(),
            'status' => Dispatch::STATUS_APPROVED,
        ]);

        $dispatchDetail = DispatchDetail::create([
            'dispatch_id' => $dispatch->id,
            'sale_id' => $sale->id,
            'sale_detail_id' => $saleDetail->id,
            'product_id' => $product->id,
            'dispatched_quantity' => 1,
            'location_id' => $location->id,
            'serial_numbers' => json_encode([$serial->serial_number]),
            'pos_return_line_id' => $returnLine->id,
        ]);

        $serial->update(['dispatch_detail_id' => $dispatchDetail->id]);

        return [$sale, $saleDetail, $dispatchDetail];
    }
}
