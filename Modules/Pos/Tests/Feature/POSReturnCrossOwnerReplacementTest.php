<?php

namespace Modules\Pos\Tests\Feature;

use Modules\People\Entities\Customer;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Pos\Services\PosReturnLifecycleService;
use Modules\Pos\Services\PosReturnReplacementGuard;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;
use Modules\Product\Entities\ProductSerialNumber;
use Modules\Product\Entities\ProductStock;
use Modules\Product\Entities\SerialNumberHistory;
use Modules\Product\Entities\Transaction;
use Modules\Sale\Entities\Dispatch;
use Modules\Sale\Entities\DispatchDetail;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SaleDetails;
use Modules\Sale\Entities\SalesOrderSerialTracking;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\Setting;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnDetail;
use Spatie\Permission\Models\Permission;

class POSReturnCrossOwnerReplacementTest extends PosTransactionFeatureTestCase
{
    protected Setting $settingA;
    protected Location $locationA;
    protected Setting $settingB;
    protected Location $locationB;
    protected $actor;
    protected PosReturnLifecycleService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('pos.access', 'web');
        Permission::findOrCreate('pos.returns.approve', 'web');

        $this->settingA = $this->createSetting('Cross-Owner Setting A');
        [, $this->locationA] = $this->createTerminalWithLocation($this->settingA);

        $this->settingB = $this->createSetting('Cross-Owner Setting B');
        [, $this->locationB] = $this->createTerminalWithLocation($this->settingB);

        $this->actor = $this->createUserForSetting($this->settingA, 'Cross-Owner Actor', [
            'pos.access',
            'pos.returns.approve',
        ]);

        $this->service = app(PosReturnLifecycleService::class);
    }

    /** @test */
    public function same_owner_replacement_still_dispatches_on_original_sale_dispatch_path(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $sale, $saleReturn] = $this->createPendingApprovalSameOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $posReturn->refresh();
        $this->assertSame(PosReturn::STATUS_COMPLETED, $posReturn->status);

        $dispatch = Dispatch::query()->where('sale_id', $sale->id)->latest('id')->first();
        $this->assertNotNull($dispatch);
        $this->assertSame(Dispatch::STATUS_APPROVED, $dispatch->status);

        $replacementSaleCount = Sale::query()
            ->where('setting_id', $this->settingA->id)
            ->where('note', 'like', '%cross-owner%')
            ->count();
        $this->assertSame(0, $replacementSaleCount, 'Same-owner replacement should not create a new cross-owner Sale.');
    }

    /** @test */
    public function cross_owner_replacement_creates_replacement_owner_sale_under_setting_b(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, , $product, $replacementSerial, $customer] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->first();

        $this->assertNotNull($newSale, 'A replacement-owner Sale under Setting B should have been created.');
        $this->assertSame($this->settingB->id, (int) $newSale->setting_id);
        $this->assertSame(Sale::STATUS_DISPATCHED, $newSale->status);
        $this->assertSame('paid', strtolower((string) $newSale->payment_status));
        $this->assertSame(
            $originalSale->date->toDateString(),
            $newSale->date->toDateString(),
            'Replacement-owner Sale should preserve the original Sale calendar date.'
        );
    }

    /** @test */
    public function cross_owner_replacement_preserves_original_date_when_approved_on_a_later_day(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, , $product, $replacementSerial, $customer] = $this->createPendingApprovalCrossOwnerReplacement();

        $originalSale->forceFill(['date' => now()->subDays(5)->toDateString()])->save();

        $this->travelTo(now()->addDays(2));
        $this->service->executeApprovalFromPreview($posReturn->id);
        $this->travelBack();

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->first();

        $this->assertNotNull($newSale, 'A replacement-owner Sale under Setting B should have been created.');
        $this->assertSame(
            $originalSale->fresh()->date->toDateString(),
            $newSale->date->toDateString(),
            'Replacement-owner Sale should preserve the original Sale calendar date even when created on a later day.'
        );

        $newPayment = $newSale->salePayments()->latest('id')->first();
        if ($newPayment !== null) {
            $this->assertSame(
                $originalSale->fresh()->date->toDateString(),
                \Illuminate\Support\Carbon::parse($newPayment->date)->toDateString(),
                'Replacement-owner payment should preserve the original Sale calendar date.'
            );
        }
    }

    /** @test */
    public function cross_owner_replacement_corrects_original_sale_detail_quantity_and_amount(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, , $product, , , $originalSaleDetail] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $originalSaleDetail->refresh();
        $this->assertSame(1, (int) $originalSaleDetail->quantity, 'Original Sale detail quantity should be reduced by the returned qty (2→1).');
    }

    /** @test */
    public function cross_owner_replacement_creates_replacement_owner_dispatch_at_setting_b_location(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, $saleReturn, $product, $replacementSerial] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->first();

        $this->assertNotNull($newSale);

        $replacementDispatch = Dispatch::query()
            ->where('sale_id', $newSale->id)
            ->first();

        $this->assertNotNull($replacementDispatch);
        $this->assertSame(Dispatch::STATUS_APPROVED, $replacementDispatch->status);

        $replacementDispatchDetail = DispatchDetail::query()
            ->where('dispatch_id', $replacementDispatch->id)
            ->first();

        $this->assertNotNull($replacementDispatchDetail);
        $this->assertSame($this->locationB->id, (int) $replacementDispatchDetail->location_id);
        $this->assertSame($product->id, (int) $replacementDispatchDetail->product_id);
    }

    /** @test */
    public function cross_owner_stock_affecting_replacement_persists_explicit_inventory_classification(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->firstOrFail();

        $detail = DispatchDetail::query()
            ->whereIn('dispatch_id', Dispatch::query()->where('sale_id', $newSale->id)->pluck('id'))
            ->firstOrFail();

        $this->assertNotNull(
            $detail->getRawOriginal('is_inventory_managed'),
            'The cross-owner producer must persist classification explicitly, never null.'
        );
        $this->assertSame(1, (int) $detail->getRawOriginal('is_inventory_managed'));
    }

    /** @test */
    public function cross_owner_stockless_replacement_is_classified_non_inventory_and_never_allocatable(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, , $saleReturn] = $this->createPendingApprovalCrossOwnerReplacement();

        // A stockless cross-owner replacement moves no inventory at Setting B.
        SaleReturnDetail::query()
            ->where('sale_return_id', $saleReturn->id)
            ->update(['stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_STOCKLESS]);
        PosReturnLine::query()
            ->where('pos_return_id', $posReturn->id)
            ->update(['stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_STOCKLESS]);

        $this->service->executeApprovalFromPreview($posReturn->id);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->firstOrFail();

        $detail = DispatchDetail::query()
            ->whereIn('dispatch_id', Dispatch::query()->where('sale_id', $newSale->id)->pluck('id'))
            ->firstOrFail();

        // (bool) null is also false, so assert the stored value explicitly.
        $this->assertNotNull(
            $detail->getRawOriginal('is_inventory_managed'),
            'A stockless cross-owner replacement must persist an explicit false, never null.'
        );
        $this->assertSame(0, (int) $detail->getRawOriginal('is_inventory_managed'));

        // Downstream: discovery must block it rather than treat it as historical evidence.
        $location = Location::findOrFail($detail->location_id);
        $location->forceFill(['is_consignment' => true, 'is_active' => true])->saveQuietly();

        app(\Modules\Consignment\Services\ConsignmentSoldSourceDiscoveryService::class)
            ->discoverForSetting((int) $location->setting_id);

        $source = \Modules\Consignment\Entities\ConsignmentSoldSource::where('dispatch_detail_id', $detail->id)->first();
        $this->assertNotNull($source);
        $this->assertTrue((bool) $source->has_reconstruction_blocker);
        $this->assertEquals('EXPLICIT_NON_INVENTORY', $source->source_snapshot['inventory_classification']);
    }

    /** @test */
    public function cross_owner_replacement_marks_replacement_serial_sold_under_setting_b_dispatch(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, , , $product, $replacementSerial] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $replacementSerial->refresh();
        $this->assertSame(ProductSerialNumber::STATUS_SOLD, (string) $replacementSerial->status);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->first();

        $tracking = SalesOrderSerialTracking::query()
            ->where('sale_id', $newSale->id)
            ->where('product_serial_number_id', $replacementSerial->id)
            ->first();

        $this->assertNotNull($tracking, 'Serial tracking record should link replacement serial to Setting B Sale.');
        $this->assertNotNull($tracking->dispatch_date);
        $this->assertNull($tracking->return_date);

        $this->assertTrue(
            SerialNumberHistory::query()
                ->where('product_serial_number_id', $replacementSerial->id)
                ->where('event_type', SerialNumberHistory::EVENT_SOLD)
                ->exists(),
            'Serial number history should record SOLD event.'
        );
    }

    /** @test */
    public function cross_owner_replacement_decrements_stock_from_setting_b_location(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, , , $product, $replacementSerial] = $this->createPendingApprovalCrossOwnerReplacement();

        $stockBefore = ProductStock::query()
            ->where('product_id', $product->id)
            ->where('location_id', $this->locationB->id)
            ->value('quantity');

        $this->service->executeApprovalFromPreview($posReturn->id);

        $stockAfter = ProductStock::query()
            ->where('product_id', $product->id)
            ->where('location_id', $this->locationB->id)
            ->value('quantity');

        $this->assertSame((int) $stockBefore - 1, (int) $stockAfter);

        $this->assertTrue(
            Transaction::query()
                ->where('product_id', $product->id)
                ->where('setting_id', $this->settingB->id)
                ->where('location_id', $this->locationB->id)
                ->where('type', 'DISPATCH_RETURN')
                ->where('quantity', -1)
                ->exists(),
            'Stock transaction should be recorded under Setting B.'
        );
    }

    /** @test */
    public function cross_owner_replacement_does_not_attach_replacement_serial_to_original_sale(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, , $product, $replacementSerial] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $trackingOnOriginalSale = SalesOrderSerialTracking::query()
            ->where('sale_id', $originalSale->id)
            ->where('product_serial_number_id', $replacementSerial->id)
            ->first();

        $this->assertNull($trackingOnOriginalSale, 'Replacement serial must NOT be tracked on the original Setting A Sale.');
    }

    /** @test */
    public function cross_owner_replacement_creates_sale_payment_on_replacement_owner_sale(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale] = $this->createPendingApprovalCrossOwnerReplacement();

        $this->service->executeApprovalFromPreview($posReturn->id);

        $newSale = Sale::query()
            ->where('setting_id', $this->settingB->id)
            ->where('note', 'like', '%' . $posReturn->reference . '%')
            ->latest('id')
            ->first();

        $this->assertNotNull($newSale);

        $syntheticPayment = \Modules\Sale\Entities\SalePayment::query()
            ->where('sale_id', $newSale->id)
            ->first();

        $this->assertNull($syntheticPayment, 'Cross-owner replacement must not create an unbacked duplicate SalePayment row.');

        $transfer = \Modules\Pos\Entities\PosOwnerPaymentTransfer::query()
            ->where('source_sale_id', $originalSale->id)
            ->where('replacement_sale_id', $newSale->id)
            ->first();

        $this->assertNotNull($transfer, 'A PosOwnerPaymentTransfer allocation should link the source Sale payment to the replacement-owner Sale.');
        $this->assertEquals(1500.0, (float) $transfer->amount);
        $this->assertEquals(1500.0, $newSale->fresh()->getEffectivePaidAmount());
        $this->assertEquals(1500.0, $originalSale->fresh()->getEffectivePaidAmount());
    }

    /** @test */
    public function cross_owner_replacement_failure_rolls_back_original_sale_correction(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        [$posReturn, $originalSale, , $product, $replacementSerial, , $originalSaleDetail] = $this->createPendingApprovalCrossOwnerReplacement();

        $originalQuantity = (int) $originalSaleDetail->quantity;

        $failingService = new class extends PosReturnLifecycleService {
            protected function adjustCrossOwnerReplacementStock(
                \Modules\SalesReturn\Entities\SaleReturnDetail $detail,
                int $settingId,
                int $locationId,
                int $quantity,
                ?int $actorId,
                string $saleReturnReference
            ): void {
                throw new \RuntimeException('Simulated stock failure for rollback test');
            }
        };

        try {
            $failingService->executeApprovalFromPreview($posReturn->id);
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('stock failure', $e->getMessage());
        }

        $this->assertSame(PosReturn::STATUS_PENDING_APPROVAL, $posReturn->fresh()->status);
        $this->assertSame($originalQuantity, (int) $originalSaleDetail->fresh()->quantity, 'Original sale detail must be unchanged after rollback.');

        $this->assertFalse(
            Sale::query()
                ->where('setting_id', $this->settingB->id)
                ->where('note', 'like', '%' . $posReturn->reference . '%')
                ->exists(),
            'No replacement-owner Sale should persist after rollback.'
        );
    }

    /** @test */
    public function replacement_serial_validation_blocks_different_product_id_even_cross_owner(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        $productA = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'PROD-A-' . uniqid(),
        ]);

        $productB = $this->createStockedProduct($this->settingB, $this->locationB, [
            'product_code' => 'PROD-B-' . uniqid(),
        ]);

        $replacementSerial = $this->createSerialNumber($productB, $this->locationB, 'SN-B-' . uniqid());

        $guard = app(PosReturnReplacementGuard::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $guard->validateReplacementSerial($productA->id, $replacementSerial->id);
    }

    /** @test */
    public function replacement_owner_resolver_returns_null_owner_when_serial_has_no_location_relationship(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        $resolver = app(\Modules\Pos\Services\PosReturnReplacementOwnerResolver::class);

        // Passing null serial returns null owner context
        $result = $resolver->resolve(null);

        $this->assertNull($result['serial']);
        $this->assertNull($result['owner_setting_id']);
        $this->assertNull($result['location_id']);
    }

    /** @test */
    public function replacement_serial_validation_blocks_inactive_serial(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);

        $product = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'PROD-INACTIVE-' . uniqid(),
        ]);

        $serial = $this->createSerialNumber($product, $this->locationA, 'SN-INACTIVE-' . uniqid());
        $serial->update(['status' => ProductSerialNumber::STATUS_SOLD]);

        $guard = app(PosReturnReplacementGuard::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $guard->validateReplacementSerial($product->id, $serial->id);
    }

    /** @test */
    public function sale_return_details_execution_context_schema_dependency_is_present(): void
    {
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasColumn('sale_return_details', 'execution_context'),
            'sale_return_details.execution_context column must exist for cross-owner replacement approval execution.'
        );
    }

    // -----------------------------------------------------------------------
    // Helper methods
    // -----------------------------------------------------------------------

    protected function createPendingApprovalSameOwnerReplacement(): array
    {
        $product = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'SAME-OWN-' . uniqid(),
            'sale_price' => 1000,
            'stock_qty' => 5,
            'serial_number_required' => true,
        ]);

        $replacementSerial = $this->createSerialNumber($product, $this->locationA, 'SN-SAME-' . uniqid());
        $replacementSerial->update(['status' => ProductSerialNumber::STATUS_ACTIVE]);

        $returnedSerial = $this->createSerialNumber($product, $this->locationA, 'SN-RET-SAME-' . uniqid());
        $returnedSerial->update(['status' => ProductSerialNumber::STATUS_SOLD]);

        $sale = Sale::query()->create([
            'setting_id' => $this->settingA->id,
            'customer_id' => null,
            'customer_name' => 'Walk-in',
            'reference' => 'SO-SAME-' . uniqid(),
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1000,
            'paid_amount' => 1000,
            'due_amount' => 0,
            'status' => 'DISPATCHED',
            'payment_status' => 'Paid',
            'payment_method' => 'CASH',
            'date' => now()->toDateString(),
        ]);

        $saleDetail = SaleDetails::query()->create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $sourceDispatch = Dispatch::query()->create([
            'sale_id' => $sale->id,
            'dispatch_date' => now(),
            'status' => Dispatch::STATUS_APPROVED,
        ]);

        $sourceDispatchDetail = DispatchDetail::query()->create([
            'dispatch_id' => $sourceDispatch->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'dispatched_quantity' => 1,
            'location_id' => $this->locationA->id,
            'tax_id' => null,
        ]);

        $posReturn = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TXN-SAME-' . uniqid(),
            'receipt_number' => 'RCP-SAME-' . uniqid(),
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-' . uniqid(),
            'reference' => 'PR-SAME-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1000,
            'created_by' => $this->actor->id,
            'updated_by' => $this->actor->id,
        ]);

        $saleReturn = SaleReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'location_id' => $this->locationA->id,
            'pos_return_id' => $posReturn->id,
            'sale_id' => $sale->id,
            'sale_reference' => $sale->reference,
            'return_type' => 'Replacement',
            'customer_id' => null,
            'customer_name' => 'Walk-in',
            'reference' => 'SR-SAME-' . uniqid(),
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'status' => 'PENDING APPROVAL',
            'approval_status' => 'PENDING',
            'payment_status' => 'PENDING',
            'payment_method' => 'CASH',
            'date' => now()->toDateString(),
        ]);

        $line = PosReturnLine::query()->create([
            'pos_return_id' => $posReturn->id,
            'pos_checkout_sale_id' => 1,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'sale_return_id' => $saleReturn->id,
            'sale_id' => $sale->id,
            'sale_detail_id' => $saleDetail->id,
            'dispatch_detail_id' => $sourceDispatchDetail->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'tax_id' => null,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'unit_price' => 1000,
            'line_total' => 1000,
            'serial_number_ids' => [$returnedSerial->id],
            'returned_serial_id' => $returnedSerial->id,
            'replacement_serial_id' => $replacementSerial->id,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'replacement_product_id' => $product->id,
            'replacement_quantity' => 1,
        ]);

        SaleReturnDetail::query()->create([
            'sale_return_id' => $saleReturn->id,
            'pos_return_line_id' => $line->id,
            'sale_detail_id' => $saleDetail->id,
            'dispatch_detail_id' => $sourceDispatchDetail->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'location_id' => $this->locationA->id,
            'tax_id' => null,
            'quantity' => 1,
            'price' => 1000,
            'unit_price' => 1000,
            'sub_total' => 1000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'serial_number_ids' => [$returnedSerial->id],
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            // No execution_mode = same_owner (null means same-owner path)
        ]);

        return [$posReturn, $sale, $saleReturn];
    }

    protected function createPendingApprovalCrossOwnerReplacement(): array
    {
        // Product exists under Setting A (same product_id used by both settings)
        $product = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'CROSS-' . uniqid(),
            'product_name' => 'Serialized Cross-Owner',
            'sale_price' => 1500,
            'stock_qty' => 2,
            'serial_number_required' => true,
        ]);

        // Setting B also has stock for the same product
        $stockB = ProductStock::query()->create([
            'product_id' => $product->id,
            'location_id' => $this->locationB->id,
            'quantity' => 3,
            'quantity_tax' => 0,
            'quantity_non_tax' => 3,
            'broken_quantity' => 0,
            'broken_quantity_non_tax' => 0,
            'broken_quantity_tax' => 0,
            'tax_id' => null,
        ]);

        $returnedSerial = $this->createSerialNumber($product, $this->locationA, 'SN-RET-' . uniqid());
        $returnedSerial->update(['status' => ProductSerialNumber::STATUS_SOLD]);

        $replacementSerial = $this->createSerialNumber($product, $this->locationB, 'SN-REP-B-' . uniqid());
        $replacementSerial->update(['status' => ProductSerialNumber::STATUS_ACTIVE]);

        $customer = Customer::query()->create([
            'setting_id' => $this->settingB->id,
            'customer_name' => 'Cross-Owner Customer',
            'customer_email' => 'cross@example.com',
            'customer_phone' => '0811111111',
        ]);

        $sale = Sale::query()->create([
            'setting_id' => $this->settingA->id,
            'customer_id' => null,
            'customer_name' => 'Walk-in',
            'reference' => 'SO-CROSS-' . uniqid(),
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 3000,
            'paid_amount' => 3000,
            'due_amount' => 0,
            'status' => 'DISPATCHED',
            'payment_status' => 'Paid',
            'payment_method' => 'CASH',
            'date' => now()->toDateString(),
        ]);

        \Modules\Sale\Entities\SalePayment::query()->create([
            'sale_id' => $sale->id,
            'amount' => 3000,
            'date' => now()->toDateString(),
            'reference' => 'PAY-CROSS-' . uniqid(),
            'payment_method' => 'CASH',
            'status' => \Modules\Sale\Entities\SalePayment::STATUS_ACTIVE,
        ]);

        $originalSaleDetail = SaleDetails::query()->create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 2,
            'price' => 1500,
            'unit_price' => 1500,
            'sub_total' => 3000,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $sourceDispatch = Dispatch::query()->create([
            'sale_id' => $sale->id,
            'dispatch_date' => now(),
            'status' => Dispatch::STATUS_APPROVED,
        ]);

        $sourceDispatchDetail = DispatchDetail::query()->create([
            'dispatch_id' => $sourceDispatch->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'dispatched_quantity' => 2,
            'location_id' => $this->locationA->id,
            'tax_id' => null,
        ]);

        $posReturn = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TXN-CROSS-' . uniqid(),
            'receipt_number' => 'RCP-CROSS-' . uniqid(),
            'source_snapshot' => [],
            'source_snapshot_hash' => 'hash-' . uniqid(),
            'reference' => 'PR-CROSS-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
            'updated_by' => $this->actor->id,
        ]);

        $saleReturn = SaleReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'location_id' => $this->locationA->id,
            'pos_return_id' => $posReturn->id,
            'sale_id' => $sale->id,
            'sale_reference' => $sale->reference,
            'return_type' => 'Replacement',
            'customer_id' => null,
            'customer_name' => 'Walk-in',
            'reference' => 'SR-CROSS-' . uniqid(),
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1500,
            'paid_amount' => 0,
            'due_amount' => 1500,
            'status' => 'PENDING APPROVAL',
            'approval_status' => 'PENDING',
            'payment_status' => 'PENDING',
            'payment_method' => 'CASH',
            'date' => now()->toDateString(),
        ]);

        $line = PosReturnLine::query()->create([
            'pos_return_id' => $posReturn->id,
            'pos_checkout_sale_id' => 1,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'sale_return_id' => $saleReturn->id,
            'sale_id' => $sale->id,
            'sale_detail_id' => $originalSaleDetail->id,
            'dispatch_detail_id' => $sourceDispatchDetail->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'tax_id' => null,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'serial_number_ids' => [$returnedSerial->id],
            'returned_serial_id' => $returnedSerial->id,
            'replacement_serial_id' => $replacementSerial->id,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'replacement_product_id' => $product->id,
            'replacement_quantity' => 1,
        ]);

        SaleReturnDetail::query()->create([
            'sale_return_id' => $saleReturn->id,
            'pos_return_line_id' => $line->id,
            'sale_detail_id' => $originalSaleDetail->id,
            'dispatch_detail_id' => $sourceDispatchDetail->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'location_id' => $this->locationA->id,
            'tax_id' => null,
            'quantity' => 1,
            'price' => 1500,
            'unit_price' => 1500,
            'sub_total' => 1500,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
            'serial_number_ids' => [$returnedSerial->id],
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'execution_context' => [
                'row_type' => 'parent',
                'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
                'execution_mode' => 'cross_owner_replacement',
                'replacement_serial_owner_setting_id' => $this->settingB->id,
                'replacement_serial_location_id' => $this->locationB->id,
                'original_sale_correction_quantity' => 1,
                'original_sale_correction_amount' => 1500,
                'generated_replacement_sale_effects' => [
                    'setting_id' => $this->settingB->id,
                    'setting_name' => 'Cross-Owner Setting B',
                    'location_id' => $this->locationB->id,
                    'location_name' => 'Location B',
                    'sale_reference' => 'generated_on_approval',
                    'customer_id' => $customer->id,
                    'customer_resolution_source' => 'existing',
                    'payment_amount' => 1500.0,
                    'dispatch_quantity' => 1.0,
                ],
            ],
        ]);

        return [$posReturn, $sale, $saleReturn, $product, $replacementSerial, $customer, $originalSaleDetail];
    }

    /**
     * Build a real end-to-end POS transaction/checkout/sale/dispatch fixture for repeated cross-owner replacement tests.
     */
    private function createMultiHopCrossOwnerFixture(float $paidAmount = 3000.0, float $totalAmount = 3000.0): array
    {
        [$terminalA] = $this->createTerminalWithLocation($this->settingA);
        $session = \Modules\Pos\Entities\PosSession::query()
            ->where('setting_id', $this->settingA->id)
            ->where('cashier_user_id', $this->actor->id)
            ->where('status', 'OPEN')
            ->first() ?? $this->openSession($this->settingA, $terminalA, $this->actor);

        $customer = Customer::factory()->create([
            'setting_id' => $this->settingA->id,
            'customer_name' => 'Lineage Customer',
        ]);

        $product = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'LIN-' . uniqid(),
            'product_name' => 'Lineage Serial Product',
            'serial_number_required' => true,
            'sale_price' => 1500,
            'product_price' => 1500,
        ]);

        // Unrelated sibling product on the same original sale to verify preservation
        $siblingProduct = $this->createStockedProduct($this->settingA, $this->locationA, [
            'product_code' => 'SIB-' . uniqid(),
            'product_name' => 'Sibling Product',
            'serial_number_required' => false,
            'sale_price' => 1500,
            'product_price' => 1500,
        ]);

        ProductStock::query()->updateOrCreate(
            ['product_id' => $product->id, 'location_id' => $this->locationA->id],
            ['setting_id' => $this->settingA->id, 'quantity' => 5, 'quantity_non_tax' => 5, 'quantity_tax' => 0, 'broken_quantity' => 0, 'broken_quantity_non_tax' => 0, 'broken_quantity_tax' => 0, 'reserved_quantity' => 0]
        );
        ProductStock::query()->updateOrCreate(
            ['product_id' => $product->id, 'location_id' => $this->locationB->id],
            ['setting_id' => $this->settingB->id, 'quantity' => 5, 'quantity_non_tax' => 5, 'quantity_tax' => 0, 'broken_quantity' => 0, 'broken_quantity_non_tax' => 0, 'broken_quantity_tax' => 0, 'reserved_quantity' => 0]
        );

        $serialA = $this->createSerialNumber($product, $this->locationA, 'SN-LIN-A-' . uniqid());
        $serialB = $this->createSerialNumber($product, $this->locationB, 'SN-LIN-B-' . uniqid());
        $serialC = $this->createSerialNumber($product, $this->locationB, 'SN-LIN-C-' . uniqid());

        $txn = \Modules\Pos\Entities\PosTransaction::query()->create([
            'setting_id' => $this->settingA->id,
            'code' => 'TXN-LIN-' . uniqid(),
            'status' => \Modules\Pos\Entities\PosTransaction::STATUS_COMPLETED,
            'created_by' => $this->actor->id,
            'owner_user_id' => $this->actor->id,
            'last_saved_by' => $this->actor->id,
            'source_pos_session_id' => $session->id,
        ]);

        $checkout = \Modules\Pos\Entities\PosCheckout::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $txn->id,
            'pos_session_id' => $session->id,
            'terminal_id' => $terminalA->id,
            'cashier_user_id' => $this->actor->id,
            'status' => \Modules\Pos\Entities\PosCheckout::STATUS_POSTED,
            'grand_total' => $totalAmount,
            'receipt_number' => 'RCP-LIN-' . uniqid(),
            'idempotency_key' => 'IDEM-LIN-' . uniqid(),
            'payload_hash' => 'HASH-LIN-' . uniqid(),
        ]);
        $txn->update(['completed_checkout_id' => $checkout->id]);

        $dueAmount = max(0.0, $totalAmount - $paidAmount);
        $saleA = Sale::query()->create([
            'setting_id' => $this->settingA->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'reference' => 'SO-LIN-A-' . uniqid(),
            'date' => now()->toDateString(),
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => $dueAmount <= 0 ? 'PAID' : 'PARTIAL',
            'payment_method' => 'CASH',
            'total_amount' => $totalAmount,
            'paid_amount' => $paidAmount,
            'due_amount' => $dueAmount,
        ]);

        $checkoutSale = \Modules\Pos\Entities\PosCheckoutSale::query()->create([
            'pos_checkout_id' => $checkout->id,
            'sale_id' => $saleA->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'split_key' => $this->settingA->id . ':' . $this->locationA->id,
            'tax_bucket' => 'non_tax',
        ]);

        $origPayment = \Modules\Sale\Entities\SalePayment::query()->create([
            'sale_id' => $saleA->id,
            'amount' => $paidAmount,
            'date' => now()->toDateString(),
            'reference' => 'PAY-LIN-' . uniqid(),
            'payment_method' => 'CASH',
            'status' => \Modules\Sale\Entities\SalePayment::STATUS_ACTIVE,
        ]);

        $detailA = SaleDetails::query()->create([
            'sale_id' => $saleA->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => 1500,
            'unit_price' => 1500,
            'sub_total' => 1500,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $siblingDetail = SaleDetails::query()->create([
            'sale_id' => $saleA->id,
            'product_id' => $siblingProduct->id,
            'product_name' => $siblingProduct->product_name,
            'product_code' => $siblingProduct->product_code,
            'quantity' => 1,
            'price' => 1500,
            'unit_price' => 1500,
            'sub_total' => 1500,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $dispatchA = Dispatch::query()->create([
            'sale_id' => $saleA->id,
            'dispatch_date' => now()->subHours(2),
            'status' => Dispatch::STATUS_APPROVED,
        ]);

        $dispatchDetailA = DispatchDetail::query()->create([
            'dispatch_id' => $dispatchA->id,
            'sale_id' => $saleA->id,
            'sale_detail_id' => $detailA->id,
            'product_id' => $product->id,
            'dispatched_quantity' => 1,
            'location_id' => $this->locationA->id,
            'serial_numbers' => json_encode([$serialA->serial_number]),
        ]);

        $serialA->update([
            'status' => ProductSerialNumber::STATUS_SOLD,
            'dispatch_detail_id' => $dispatchDetailA->id,
            'location_id' => $this->locationA->id,
        ]);

        return [
            'txn' => $txn,
            'checkout' => $checkout,
            'checkoutSale' => $checkoutSale,
            'customer' => $customer,
            'product' => $product,
            'serialA' => $serialA,
            'serialB' => $serialB,
            'serialC' => $serialC,
            'saleA' => $saleA,
            'detailA' => $detailA,
            'siblingDetail' => $siblingDetail,
            'dispatchDetailA' => $dispatchDetailA,
            'origPayment' => $origPayment,
        ];
    }

    /** @test */
    public function pending_254_shaped_b_to_a_return_executes_without_recreation_and_conserves_stock_and_accounting(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);
        $planner = app(\Modules\Pos\Services\PosReturnApprovalPreviewPlannerService::class);
        $snapshotService = app(\Modules\Pos\Services\PosReturnSnapshotService::class);

        foreach ([3000.0, 2000.0] as $initialPaid) {
            $fx = $this->createMultiHopCrossOwnerFixture($initialPaid, 3000.0);

            // Step 1: Execute A (Setting A) -> B (Setting B)
            $snapshot1 = $snapshotService->build($fx['txn']->id);
            $return1 = PosReturn::query()->create([
                'setting_id' => $this->settingA->id,
                'pos_transaction_id' => $fx['txn']->id,
                'pos_checkout_id' => $fx['checkout']->id,
                'transaction_code' => $fx['txn']->code,
                'receipt_number' => $fx['checkout']->receipt_number,
                'source_snapshot' => $snapshot1,
                'source_snapshot_hash' => $snapshot1['hash'],
                'reference' => 'PR-HOP1-' . uniqid(),
                'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
                'status' => PosReturn::STATUS_PENDING_APPROVAL,
                'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
                'total_amount' => 1500,
                'created_by' => $this->actor->id,
            ]);
            PosReturnLine::query()->create([
                'pos_return_id' => $return1->id,
                'pos_checkout_sale_id' => $fx['checkoutSale']->id,
                'sale_id' => $fx['saleA']->id,
                'sale_detail_id' => $fx['detailA']->id,
                'dispatch_detail_id' => $fx['dispatchDetailA']->id,
                'source_setting_id' => $this->settingA->id,
                'source_location_id' => $this->locationA->id,
                'product_id' => $fx['product']->id,
                'product_name' => $fx['product']->product_name,
                'product_code' => $fx['product']->product_code,
                'quantity' => 1,
                'unit_price' => 1500,
                'line_total' => 1500,
                'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
                'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
                'returned_serial_id' => $fx['serialA']->id,
                'replacement_serial_id' => $fx['serialB']->id,
                'replacement_quantity' => 1,
            ]);

            $plan1 = $planner->plan($return1->fresh());
            $this->assertFalse($plan1['is_blocked'], json_encode($plan1['blockers']));
            $this->service->executeApprovalFromPreview($return1->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $plan1);

            $return1->refresh();
            $this->assertSame(PosReturn::STATUS_COMPLETED, $return1->status);
            $return1UpdatedAt = $return1->updated_at->toIso8601String();

            $saleB = Sale::query()
                ->where('setting_id', $this->settingB->id)
                ->where('note', 'like', '%' . $return1->reference . '%')
                ->firstOrFail();
            $dispatchDetailB = DispatchDetail::query()
                ->where('sale_id', $saleB->id)
                ->where('pos_return_line_id', $return1->lines()->first()->id)
                ->firstOrFail();

            // Step 2: Create #254-shaped pending return B -> A retaining original source references
            $snapshot2 = $snapshotService->build($fx['txn']->id);
            $return2 = PosReturn::query()->create([
                'setting_id' => $this->settingA->id,
                'pos_transaction_id' => $fx['txn']->id,
                'pos_checkout_id' => $fx['checkout']->id,
                'transaction_code' => $fx['txn']->code,
                'receipt_number' => $fx['checkout']->receipt_number,
                'source_snapshot' => $snapshot2,
                'source_snapshot_hash' => $snapshot2['hash'],
                'reference' => 'PR-HOP2-' . uniqid(),
                'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
                'status' => PosReturn::STATUS_PENDING_APPROVAL,
                'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
                'total_amount' => 1500,
                'created_by' => $this->actor->id,
            ]);
            $line2 = PosReturnLine::query()->create([
                'pos_return_id' => $return2->id,
                'pos_checkout_sale_id' => $fx['checkoutSale']->id,
                'sale_id' => $fx['saleA']->id,
                'sale_detail_id' => $fx['detailA']->id,
                'dispatch_detail_id' => $fx['dispatchDetailA']->id,
                'source_setting_id' => $this->settingA->id,
                'source_location_id' => $this->locationA->id,
                'product_id' => $fx['product']->id,
                'product_name' => $fx['product']->product_name,
                'product_code' => $fx['product']->product_code,
                'quantity' => 1,
                'unit_price' => 1500,
                'line_total' => 1500,
                'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
                'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
                'returned_serial_id' => $fx['serialB']->id,
                'replacement_serial_id' => $fx['serialA']->id,
                'replacement_quantity' => 1,
            ]);

            $plan2 = $planner->plan($return2->fresh());
            $this->assertFalse($plan2['is_blocked'], json_encode($plan2['blockers']));
            $this->assertSame($saleB->id, (int) $plan2['groups'][0]['planned_header']['sale_id']);
            $this->assertSame($dispatchDetailB->id, (int) $plan2['groups'][0]['planned_details'][0]['dispatch_detail_id']);
            $this->assertSame('cross_owner_replacement', $plan2['groups'][0]['planned_details'][0]['execution_mode']);

            // Execute same pending return #2 without recreation
            $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $plan2);

            $return2->refresh();
            $line2->refresh();
            $this->assertSame(PosReturn::STATUS_COMPLETED, $return2->status);
            $this->assertSame($saleB->id, (int) $line2->sale_id);
            $this->assertSame($dispatchDetailB->id, (int) $line2->dispatch_detail_id);
            $this->assertSame($fx['saleA']->id, (int) data_get($line2->line_meta, 'original_sale_id'));

            // Prior completed return #1 remains unchanged
            $return1->refresh();
            $this->assertSame(PosReturn::STATUS_COMPLETED, $return1->status);
            $this->assertSame($return1UpdatedAt, $return1->updated_at->toIso8601String());

            // Serial state: B returned to Location B (ACTIVE), A dispatched to customer (SOLD) on new Setting A sale
            $fx['serialB']->refresh();
            $fx['serialA']->refresh();
            $this->assertSame(ProductSerialNumber::STATUS_ACTIVE, $fx['serialB']->status);
            $this->assertSame($this->locationB->id, (int) $fx['serialB']->location_id);
            $this->assertSame(ProductSerialNumber::STATUS_SOLD, $fx['serialA']->status);
            $this->assertNotNull($fx['serialA']->dispatch_detail_id);

            // Stock buckets conserved: A had 5 -> +1 (hop1) -> -1 (hop2) = 5; B had 5 -> -1 (hop1) -> +1 (hop2) = 5
            $stockA = ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationA->id)->first();
            $stockB = ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationB->id)->first();
            $this->assertSame(5.0, (float) $stockA->quantity);
            $this->assertSame(5.0, (float) $stockB->quantity);

            // Aggregate charge, effective paid, and debt conserved across all sales for this customer
            $allSales = Sale::query()->where('customer_id', $fx['customer']->id)->get();
            $this->assertEqualsWithDelta(3000.0, (float) $allSales->sum('total_amount'), 0.01);
            $this->assertEqualsWithDelta($initialPaid, (float) $allSales->sum('paid_amount'), 0.01);
            $this->assertEqualsWithDelta(3000.0 - $initialPaid, (float) $allSales->sum('due_amount'), 0.01);

            // Sibling line on original sale untouched
            $fx['siblingDetail']->refresh();
            $this->assertSame(1, (int) $fx['siblingDetail']->quantity);
            $this->assertEqualsWithDelta(1500.0, (float) $fx['siblingDetail']->sub_total, 0.01);
        }
    }

    /** @test */
    public function conflicting_existing_linked_sale_return_remains_blocked(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);
        $planner = app(\Modules\Pos\Services\PosReturnApprovalPreviewPlannerService::class);
        $snapshotService = app(\Modules\Pos\Services\PosReturnSnapshotService::class);
        $fx = $this->createMultiHopCrossOwnerFixture();

        // Complete Hop 1: A -> B
        $snapshot1 = $snapshotService->build($fx['txn']->id);
        $return1 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot1,
            'source_snapshot_hash' => $snapshot1['hash'],
            'reference' => 'PR-CONF1-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return1->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialA']->id,
            'replacement_serial_id' => $fx['serialB']->id,
            'replacement_quantity' => 1,
        ]);
        $this->service->executeApprovalFromPreview($return1->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $planner->plan($return1->fresh()));

        // Pending Return 2 with a conflicting pre-linked SaleReturn pointing at original Sale A
        $snapshot2 = $snapshotService->build($fx['txn']->id);
        $return2 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot2,
            'source_snapshot_hash' => $snapshot2['hash'],
            'reference' => 'PR-CONF2-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return2->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialB']->id,
            'replacement_serial_id' => $fx['serialA']->id,
            'replacement_quantity' => 1,
        ]);
        SaleReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'location_id' => $this->locationA->id,
            'pos_return_id' => $return2->id,
            'sale_id' => $fx['saleA']->id,
            'sale_reference' => $fx['saleA']->reference,
            'return_type' => 'Replacement',
            'customer_id' => $fx['customer']->id,
            'customer_name' => $fx['customer']->customer_name,
            'reference' => 'SR-CONFLICT-' . uniqid(),
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 1500,
            'paid_amount' => 0,
            'due_amount' => 1500,
            'status' => 'PENDING APPROVAL',
            'approval_status' => 'PENDING',
            'payment_status' => 'PENDING',
            'payment_method' => 'CASH',
            'date' => now()->toDateString(),
        ]);

        $plan2 = $planner->plan($return2->fresh());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Linked Sales Returns conflict with the latest approval preview plan.');
        $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $plan2);
    }

    /** @test */
    public function same_owner_continuation_after_cross_owner_hop_uses_current_sale_without_extra_owner_transfer(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);
        $planner = app(\Modules\Pos\Services\PosReturnApprovalPreviewPlannerService::class);
        $snapshotService = app(\Modules\Pos\Services\PosReturnSnapshotService::class);
        $resolver = app(\Modules\Pos\Services\PosReturnSerialReplacementChainResolver::class);
        $fx = $this->createMultiHopCrossOwnerFixture();

        // Hop 1: A (Setting A) -> B (Setting B)
        $snapshot1 = $snapshotService->build($fx['txn']->id);
        $return1 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot1,
            'source_snapshot_hash' => $snapshot1['hash'],
            'reference' => 'PR-CONT1-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return1->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialA']->id,
            'replacement_serial_id' => $fx['serialB']->id,
            'replacement_quantity' => 1,
        ]);
        $this->service->executeApprovalFromPreview($return1->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $planner->plan($return1->fresh()));

        $saleCountBeforeSameOwner = Sale::query()->where('customer_id', $fx['customer']->id)->count();

        // Hop 2: B (Setting B) -> C (Setting B, same-owner continuation!)
        $snapshot2 = $snapshotService->build($fx['txn']->id);
        $return2 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot2,
            'source_snapshot_hash' => $snapshot2['hash'],
            'reference' => 'PR-CONT2-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return2->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialB']->id,
            'replacement_serial_id' => $fx['serialC']->id,
            'replacement_quantity' => 1,
        ]);

        $plan2 = $planner->plan($return2->fresh());
        $this->assertFalse($plan2['is_blocked'], json_encode($plan2['blockers']));
        $this->assertSame('same_owner_replacement', $plan2['groups'][0]['planned_details'][0]['execution_mode']);

        $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $plan2);
        $this->assertSame(PosReturn::STATUS_COMPLETED, $return2->fresh()->status);

        // No extra cross-owner Sale created for the same-owner step
        $this->assertSame($saleCountBeforeSameOwner, Sale::query()->where('customer_id', $fx['customer']->id)->count());

        // Current held serial is C under Setting B, with ordered completed history
        $ctx = $resolver->resolveCurrentFulfillmentContext(
            $fx['serialA']->id,
            $fx['checkout']->id,
            $fx['txn']->id,
            $fx['dispatchDetailA']->id
        );
        $this->assertSame($fx['serialC']->id, $ctx['serial_id']);
        $this->assertSame($this->settingB->id, $ctx['setting_id']);
        $this->assertSame(2, $ctx['hop_count']);
    }

    /** @test */
    public function stale_preview_state_change_and_duplicate_claim_are_rejected_atomically(): void
    {
        $this->actingAsInSetting($this->actor, $this->settingA);
        $planner = app(\Modules\Pos\Services\PosReturnApprovalPreviewPlannerService::class);
        $snapshotService = app(\Modules\Pos\Services\PosReturnSnapshotService::class);
        $fx = $this->createMultiHopCrossOwnerFixture();

        // Complete Hop 1: A -> B
        $snapshot1 = $snapshotService->build($fx['txn']->id);
        $return1 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot1,
            'source_snapshot_hash' => $snapshot1['hash'],
            'reference' => 'PR-ATOM1-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return1->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialA']->id,
            'replacement_serial_id' => $fx['serialB']->id,
            'replacement_quantity' => 1,
        ]);
        $this->service->executeApprovalFromPreview($return1->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $planner->plan($return1->fresh()));

        // Pending Return 2: B -> A
        $snapshot2 = $snapshotService->build($fx['txn']->id);
        $return2 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot2,
            'source_snapshot_hash' => $snapshot2['hash'],
            'reference' => 'PR-ATOM2-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        $line2 = PosReturnLine::query()->create([
            'pos_return_id' => $return2->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialB']->id,
            'replacement_serial_id' => $fx['serialA']->id,
            'replacement_quantity' => 1,
        ]);

        // Preview is ready before state change
        $stalePlan = $planner->plan($return2->fresh());
        $this->assertFalse($stalePlan['is_blocked']);

        // State changes after preview: replacement serial A becomes unavailable (SOLD)
        $fx['serialA']->refresh()->update(['status' => ProductSerialNumber::STATUS_SOLD]);

        try {
            $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $stalePlan);
            $this->fail('Expected stale preview execution to be rejected when replacement serial became unavailable.');
        } catch (\RuntimeException $e) {
            // Expected rejection
        }

        // Atomicity: no partial context update, no linked SaleReturn
        $return2->refresh();
        $line2->refresh();
        $this->assertSame(PosReturn::STATUS_PENDING_APPROVAL, $return2->status);
        $this->assertSame(0, $return2->saleReturns()->count());
        $this->assertSame($fx['saleA']->id, (int) $line2->sale_id);
        $this->assertSame($fx['dispatchDetailA']->id, (int) $line2->dispatch_detail_id);

        // Restore serial A to ACTIVE, retry succeeds cleanly without duplicates
        $fx['serialA']->update(['status' => ProductSerialNumber::STATUS_ACTIVE]);
        $freshPlan = $planner->plan($return2->fresh());

        // Duplicate occurrence claim: a competing pending return claiming B on the same occurrence blocks approval
        $competingReturn = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot2,
            'source_snapshot_hash' => $snapshot2['hash'],
            'reference' => 'PR-DUPCLAIM-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $competingReturn->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialB']->id,
            'replacement_serial_id' => $fx['serialC']->id,
            'replacement_quantity' => 1,
        ]);

        try {
            $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $freshPlan);
            $this->fail('Expected competing pending claim on the same occurrence to block approval.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sudah diklaim', $e->getMessage());
        }
        $competingReturn->update(['status' => PosReturn::STATUS_CANCELLED]);

        // Injected failure AFTER writes (SaleReturn created + PosReturnLine context updated, failing on replacement Sale::creating)
        $stockABefore = (float) ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationA->id)->value('quantity');
        $stockBBefore = (float) ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationB->id)->value('quantity');
        $saleCountBefore = Sale::query()->where('customer_id', $fx['customer']->id)->count();

        $shouldFailOnce = true;
        Sale::creating(function () use (&$shouldFailOnce) {
            if ($shouldFailOnce) {
                $shouldFailOnce = false;
                throw new \RuntimeException('Injected cross-owner sale creation failure');
            }
        });

        try {
            $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $freshPlan);
            $this->fail('Expected injected failure to abort transaction.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Injected cross-owner sale creation failure', $e->getMessage());
        }

        // Full rollback verified: no partial context, linked SaleReturn, stock, serial, or Sale writes
        $return2->refresh();
        $line2->refresh();
        $this->assertSame(PosReturn::STATUS_PENDING_APPROVAL, $return2->status);
        $this->assertSame(0, $return2->saleReturns()->count());
        $this->assertSame($fx['saleA']->id, (int) $line2->sale_id);
        $this->assertSame($fx['dispatchDetailA']->id, (int) $line2->dispatch_detail_id);
        $this->assertSame($stockABefore, (float) ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationA->id)->value('quantity'));
        $this->assertSame($stockBBefore, (float) ProductStock::where('product_id', $fx['product']->id)->where('location_id', $this->locationB->id)->value('quantity'));
        $this->assertSame($saleCountBefore, Sale::query()->where('customer_id', $fx['customer']->id)->count());

        // Retry succeeds cleanly once
        $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $planner->plan($return2->fresh()));
        $this->assertSame(PosReturn::STATUS_COMPLETED, $return2->fresh()->status);
        $this->assertSame(1, $return2->fresh()->saleReturns()->count());
        $saleCountAfterSuccess = Sale::query()->where('customer_id', $fx['customer']->id)->count();

        // Duplicate approval of already-completed return is rejected with zero duplicate effects
        try {
            $this->service->executeApprovalFromPreview($return2->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $freshPlan);
            $this->fail('Expected duplicate approval of completed return to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Only pending approval returns', $e->getMessage());
        }
        $this->assertSame($saleCountAfterSuccess, Sale::query()->where('customer_id', $fx['customer']->id)->count());
        $this->assertSame(1, $return2->fresh()->saleReturns()->count());

        // Subsequent return of newly held A (A -> B -> A -> C): verifies reused serial A is a distinct eligible occurrence
        $snapshot3 = $snapshotService->build($fx['txn']->id);
        $return3 = PosReturn::query()->create([
            'setting_id' => $this->settingA->id,
            'pos_transaction_id' => $fx['txn']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'transaction_code' => $fx['txn']->code,
            'receipt_number' => $fx['checkout']->receipt_number,
            'source_snapshot' => $snapshot3,
            'source_snapshot_hash' => $snapshot3['hash'],
            'reference' => 'PR-HOP3-' . uniqid(),
            'return_option' => PosReturn::OPTION_PRODUCT_REPLACEMENT,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'total_amount' => 1500,
            'created_by' => $this->actor->id,
        ]);
        PosReturnLine::query()->create([
            'pos_return_id' => $return3->id,
            'pos_checkout_sale_id' => $fx['checkoutSale']->id,
            'sale_id' => $fx['saleA']->id,
            'sale_detail_id' => $fx['detailA']->id,
            'dispatch_detail_id' => $fx['dispatchDetailA']->id,
            'source_setting_id' => $this->settingA->id,
            'source_location_id' => $this->locationA->id,
            'product_id' => $fx['product']->id,
            'product_name' => $fx['product']->product_name,
            'product_code' => $fx['product']->product_code,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
            'stock_behavior' => PosReturnLine::STOCK_BEHAVIOR_MANAGED,
            'resolution' => PosReturnLine::RESOLUTION_PRODUCT_REPLACEMENT,
            'returned_serial_id' => $fx['serialA']->id,
            'replacement_serial_id' => $fx['serialC']->id,
            'replacement_quantity' => 1,
        ]);

        $plan3 = $planner->plan($return3->fresh());
        $this->assertFalse($plan3['is_blocked'], json_encode($plan3['blockers']));
        $this->service->executeApprovalFromPreview($return3->id, PosReturn::OPTION_PRODUCT_REPLACEMENT, $plan3);
        $this->assertSame(PosReturn::STATUS_COMPLETED, $return3->fresh()->status);

        $finalCtx = app(\Modules\Pos\Services\PosReturnSerialReplacementChainResolver::class)->resolveCurrentFulfillmentContext(
            $fx['serialA']->id,
            $fx['checkout']->id,
            $fx['txn']->id,
            $fx['dispatchDetailA']->id
        );
        $this->assertSame($fx['serialC']->id, $finalCtx['serial_id']);
        $this->assertSame(3, $finalCtx['hop_count']);
    }
}
