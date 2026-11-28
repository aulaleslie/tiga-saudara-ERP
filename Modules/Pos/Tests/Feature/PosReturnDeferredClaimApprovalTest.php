<?php

namespace Modules\Pos\Tests\Feature;

use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnLine;
use Modules\Pos\Entities\PosReturnRefundClaim;
use Modules\Pos\Entities\PosSessionCashEvent;
use Modules\Pos\Services\PosReturnLifecycleService;
use Modules\Pos\Tests\Feature\Support\PosTransactionFeatureTestCase;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SaleDetails;
use Modules\Sale\Entities\SalePayment;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnDetail;
use Modules\SalesReturn\Entities\SaleReturnPayment;
use Spatie\Permission\Models\Permission;

class PosReturnDeferredClaimApprovalTest extends PosTransactionFeatureTestCase
{
    protected $setting;
    protected $approver;
    protected $terminal;
    protected $location;
    protected $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting = $this->createSetting('POS Deferred Claim Test');

        foreach ([
            'pos.returns.view',
            'pos.returns.approve',
            'pos.returns.settle',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->approver = $this->createUserForSetting($this->setting, 'Approver', [
            'pos.access',
            'pos.returns.view',
            'pos.returns.approve',
            'pos.returns.settle',
        ]);

        [$this->terminal, $this->location] = $this->createTerminalWithLocation($this->setting);
        $this->session = $this->openSession($this->setting, $this->terminal, $this->approver);
    }

    public function test_approval_with_paid_sale_creates_unpaid_claim_and_defers_payment(): void
    {
        [$posReturn, $saleReturn] = $this->seedPendingCashReturn(
            saleTotal: 200000,
            salePaid: 200000,
            returnAmount: 200000
        );

        $this->actingAsInSetting($this->approver, $this->setting);

        app(PosReturnLifecycleService::class)->executeApprovalFromPreview($posReturn->id);

        $posReturn->refresh();
        $saleReturn->refresh();

        $this->assertSame(PosReturn::STATUS_AWAITING_SETTLEMENT, $posReturn->status);
        $this->assertSame('Menunggu Pembayaran', $posReturn->status_label);
        $this->assertNull($posReturn->settled_at);
        $this->assertNull($posReturn->settled_by);

        $this->assertSame('AWAITING SETTLEMENT', $saleReturn->status);
        $this->assertSame(0.0, (float) $saleReturn->paid_amount);
        $this->assertSame('UNPAID', strtoupper((string) $saleReturn->payment_status));
        $this->assertNull($saleReturn->settled_at);

        // No SaleReturnPayment or RETURN_REFUND_OUT cash event created at approval
        $this->assertSame(0, SaleReturnPayment::where('sale_return_id', $saleReturn->id)->count());
        $this->assertSame(0, PosSessionCashEvent::where('event_type', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT)->count());

        // Claim and allocation persisted
        $claim = PosReturnRefundClaim::where('pos_return_id', $posReturn->id)->first();
        $this->assertNotNull($claim);
        $this->assertSame(PosReturnRefundClaim::STATUS_UNPAID, $claim->status);
        $this->assertSame(PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1, $claim->policy_version);
        $this->assertSame(20000000, $claim->amount_minor);
        $this->assertSame(0, $claim->debt_reduction_minor);
        $this->assertTrue($claim->allocationsMatchClaimTotal());

        // Legacy settle endpoint is blocked for claims
        $this->expectException(\RuntimeException::class);
        app(PosReturnLifecycleService::class)->settlePaymentReturn($posReturn->id);
    }

    public function test_approval_with_debt_only_sale_completes_immediately_without_claim(): void
    {
        [$posReturn, $saleReturn] = $this->seedPendingCashReturn(
            saleTotal: 200000,
            salePaid: 0,
            returnAmount: 200000
        );

        $this->actingAsInSetting($this->approver, $this->setting);

        app(PosReturnLifecycleService::class)->executeApprovalFromPreview($posReturn->id);

        $posReturn->refresh();
        $saleReturn->refresh();

        $this->assertSame(PosReturn::STATUS_COMPLETED, $posReturn->status);
        $this->assertSame('COMPLETED', $saleReturn->status);
        $this->assertSame(0, PosReturnRefundClaim::where('pos_return_id', $posReturn->id)->count());
        $this->assertSame(0, SaleReturnPayment::where('sale_return_id', $saleReturn->id)->count());
    }

    public function test_approval_with_partial_debt_and_cash_refund_separates_claim_and_debt_reduction(): void
    {
        [$posReturn, $saleReturn] = $this->seedPendingCashReturn(
            saleTotal: 800000,
            salePaid: 200000,
            returnAmount: 800000
        );

        $this->actingAsInSetting($this->approver, $this->setting);

        app(PosReturnLifecycleService::class)->executeApprovalFromPreview($posReturn->id);

        $posReturn->refresh();
        $claim = PosReturnRefundClaim::where('pos_return_id', $posReturn->id)->first();

        $this->assertNotNull($claim);
        $this->assertSame(PosReturn::STATUS_AWAITING_SETTLEMENT, $posReturn->status);
        $this->assertSame(20000000, $claim->amount_minor);
        $this->assertSame(60000000, $claim->debt_reduction_minor);
        $this->assertSame(0, SaleReturnPayment::where('sale_return_id', $saleReturn->id)->count());
    }

    private function seedPendingCashReturn(float $saleTotal, float $salePaid, float $returnAmount): array
    {
        $category = \Modules\Product\Entities\Category::create([
            'category_code' => 'CAT-' . uniqid(),
            'category_name' => 'Test Cat',
            'setting_id' => $this->setting->id,
            'created_by' => $this->approver->id,
        ]);

        $product = \Modules\Product\Entities\Product::create([
            'category_id' => $category->id,
            'product_name' => 'Test Product',
            'product_code' => 'PRD-' . uniqid(),
            'product_quantity' => 10,
            'product_cost' => $saleTotal * 0.5,
            'product_price' => $saleTotal,
            'product_unit' => 'pcs',
            'product_stock_alert' => 1,
            'setting_id' => $this->setting->id,
        ]);

        $sale = Sale::create([
            'date' => now()->toDateString(),
            'reference' => 'SL-' . uniqid(),
            'customer_name' => 'Test Customer',
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => $saleTotal,
            'paid_amount' => $salePaid,
            'due_amount' => max(0, $saleTotal - $salePaid),
            'status' => 'Completed',
            'payment_status' => $salePaid >= $saleTotal ? 'Paid' : ($salePaid > 0 ? 'Partial' : 'Unpaid'),
            'payment_method' => 'CASH',
            'setting_id' => $this->setting->id,
        ]);

        if ($salePaid > 0) {
            SalePayment::create([
                'sale_id' => $sale->id,
                'amount' => $salePaid,
                'date' => now()->toDateString(),
                'reference' => 'SP-' . uniqid(),
                'payment_method' => 'CASH',
            ]);
        }

        $saleDetail = SaleDetails::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => $saleTotal,
            'unit_price' => $saleTotal,
            'sub_total' => $saleTotal,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        $posReturn = PosReturn::create([
            'reference' => 'PR-' . uniqid(),
            'setting_id' => $this->setting->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TRX-' . uniqid(),
            'receipt_number' => 'RCP-' . uniqid(),
            'customer_name' => 'Test Customer',
            'return_option' => PosReturn::OPTION_CASH_RETURN,
            'status' => PosReturn::STATUS_PENDING_APPROVAL,
            'approval_status' => PosReturn::APPROVAL_STATUS_PENDING,
            'source_snapshot' => [],
            'source_snapshot_hash' => sha1(uniqid()),
            'total_amount' => $returnAmount,
            'created_by' => $this->approver->id,
        ]);

        $line = PosReturnLine::create([
            'pos_return_id' => $posReturn->id,
            'pos_checkout_sale_id' => 1,
            'sale_id' => $sale->id,
            'sale_detail_id' => $saleDetail->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'source_setting_id' => $this->setting->id,
            'source_location_id' => $this->location->id,
            'quantity' => 1,
            'unit_price' => $returnAmount,
            'line_total' => $returnAmount,
            'resolution' => PosReturnLine::RESOLUTION_CASH_RETURN,
            'stock_behavior' => 'stock_managed',
            'expected_cash_amount' => $returnAmount,
        ]);

        $saleReturn = SaleReturn::create([
            'date' => now()->toDateString(),
            'reference' => 'SR-' . uniqid(),
            'sale_id' => $sale->id,
            'sale_reference' => $sale->reference,
            'customer_name' => 'Test Customer',
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => $returnAmount,
            'paid_amount' => 0,
            'due_amount' => $returnAmount,
            'status' => 'Pending',
            'approval_status' => 'PENDING',
            'payment_status' => 'Unpaid',
            'payment_method' => 'CASH',
            'setting_id' => $this->setting->id,
            'location_id' => $this->location->id,
            'pos_return_id' => $posReturn->id,
        ]);

        SaleReturnDetail::create([
            'sale_return_id' => $saleReturn->id,
            'sale_detail_id' => $saleDetail->id,
            'pos_return_line_id' => $line->id,
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price' => $returnAmount,
            'unit_price' => $returnAmount,
            'sub_total' => $returnAmount,
            'product_discount_amount' => 0,
            'product_discount_type' => 'fixed',
            'product_tax_amount' => 0,
        ]);

        return [$posReturn, $saleReturn];
    }
}
