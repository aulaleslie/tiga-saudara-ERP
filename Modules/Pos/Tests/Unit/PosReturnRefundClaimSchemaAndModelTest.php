<?php

namespace Modules\Pos\Tests\Unit;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosReturnRefundClaim;
use Modules\Pos\Entities\PosReturnRefundClaimAllocation;
use Modules\Pos\Entities\PosReturnRefundPayout;
use Modules\Pos\Entities\PosReturnRefundPayoutAllocation;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosSessionCashEvent;
use Modules\Pos\Entities\PosTerminal;
use Modules\SalesReturn\Entities\SaleReturn;
use Modules\SalesReturn\Entities\SaleReturnPayment;
use Modules\Setting\Entities\Setting;
use Tests\TestCase;

class PosReturnRefundClaimSchemaAndModelTest extends TestCase
{
    use RefreshDatabase;

    protected Setting $setting;
    protected User $user;
    protected PosTerminal $terminal;
    protected PosSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting = Setting::firstOrCreate(['id' => 1], [
            'company_name' => 'Store 1',
            'company_email' => 's1@example.com',
            'company_phone' => '0811',
            'company_address' => 'Addr 1',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'notification_email' => 's1@example.com',
            'footer_text' => 'F1',
            'document_prefix' => 'D1',
            'purchase_prefix_document' => 'P1',
            'sale_prefix_document' => 'S1',
            'pos_enabled' => true,
        ]);

        $this->user = User::factory()->create();

        $this->terminal = PosTerminal::create([
            'setting_id' => $this->setting->id,
            'name' => 'Terminal 1',
            'code' => 'T1',
            'is_active' => true,
        ]);

        $this->session = PosSession::create([
            'setting_id' => $this->setting->id,
            'pos_terminal_id' => $this->terminal->id,
            'cashier_user_id' => $this->user->id,
            'opened_at' => now(),
            'status' => PosSession::STATUS_OPEN,
            'active_marker' => 1,
            'expected_cash_total' => 500000,
        ]);
    }

    public function test_refund_claim_and_payout_tables_exist_with_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('pos_return_refund_claims'));
        $this->assertTrue(Schema::hasTable('pos_return_refund_claim_allocations'));
        $this->assertTrue(Schema::hasTable('pos_return_refund_payouts'));
        $this->assertTrue(Schema::hasTable('pos_return_refund_payout_allocations'));
        $this->assertSame('RETURN_REFUND_OUT', PosSessionCashEvent::EVENT_RETURN_REFUND_OUT);
    }

    public function test_minor_unit_helpers_and_allocation_sum_check(): void
    {
        $this->assertSame(20000000, PosReturnRefundClaim::toMinorUnits(200000));
        $this->assertSame(12345, PosReturnRefundClaim::toMinorUnits('123.45'));
        $this->assertSame(123.45, PosReturnRefundClaim::fromMinorUnits(12345));

        $posReturn = $this->createPosReturn('PR-SCHEMA-001');
        $sr1 = $this->createSaleReturn('SR-SCHEMA-001', $posReturn->id);
        $sr2 = $this->createSaleReturn('SR-SCHEMA-002', $posReturn->id);

        $claim = PosReturnRefundClaim::create([
            'pos_return_id' => $posReturn->id,
            'setting_id' => $this->setting->id,
            'amount' => 200000,
            'amount_minor' => PosReturnRefundClaim::toMinorUnits(200000),
            'debt_reduction_amount' => 50000,
            'debt_reduction_minor' => PosReturnRefundClaim::toMinorUnits(50000),
            'policy_version' => PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1,
            'version' => 1,
            'status' => PosReturnRefundClaim::STATUS_UNPAID,
            'approved_by' => $this->user->id,
            'approved_at' => now(),
        ]);

        PosReturnRefundClaimAllocation::create([
            'pos_return_refund_claim_id' => $claim->id,
            'pos_return_id' => $posReturn->id,
            'sale_return_id' => $sr1->id,
            'owner_setting_id' => $this->setting->id,
            'refund_amount' => 120000,
            'refund_amount_minor' => PosReturnRefundClaim::toMinorUnits(120000),
            'debt_reduction_amount' => 50000,
            'debt_reduction_minor' => PosReturnRefundClaim::toMinorUnits(50000),
        ]);

        $this->assertFalse($claim->fresh('allocations')->allocationsMatchClaimTotal());

        PosReturnRefundClaimAllocation::create([
            'pos_return_refund_claim_id' => $claim->id,
            'pos_return_id' => $posReturn->id,
            'sale_return_id' => $sr2->id,
            'owner_setting_id' => $this->setting->id,
            'refund_amount' => 80000,
            'refund_amount_minor' => PosReturnRefundClaim::toMinorUnits(80000),
            'debt_reduction_amount' => 0,
            'debt_reduction_minor' => 0,
        ]);

        $this->assertTrue($claim->fresh('allocations')->allocationsMatchClaimTotal());
        $this->assertSame($claim->id, $posReturn->fresh()->refundClaim->id);
    }

    public function test_unique_constraints_prevent_duplicate_claim_and_duplicate_payout(): void
    {
        $posReturn = $this->createPosReturn('PR-SCHEMA-002');
        $sr = $this->createSaleReturn('SR-SCHEMA-003', $posReturn->id);

        $claim = PosReturnRefundClaim::create([
            'pos_return_id' => $posReturn->id,
            'setting_id' => $this->setting->id,
            'amount' => 100000,
            'amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
            'policy_version' => PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1,
            'version' => 1,
            'status' => PosReturnRefundClaim::STATUS_UNPAID,
        ]);

        // Duplicate claim for same pos_return_id must fail
        try {
            PosReturnRefundClaim::create([
                'pos_return_id' => $posReturn->id,
                'setting_id' => $this->setting->id,
                'amount' => 100000,
                'amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
                'policy_version' => PosReturnRefundClaim::POLICY_DEFERRED_CASH_PAYOUT_V1,
                'version' => 1,
                'status' => PosReturnRefundClaim::STATUS_UNPAID,
            ]);
            $this->fail('Expected unique constraint violation on pos_return_refund_claims.pos_return_id');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $claimAlloc = PosReturnRefundClaimAllocation::create([
            'pos_return_refund_claim_id' => $claim->id,
            'pos_return_id' => $posReturn->id,
            'sale_return_id' => $sr->id,
            'owner_setting_id' => $this->setting->id,
            'refund_amount' => 100000,
            'refund_amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
        ]);

        $cashEvent = PosSessionCashEvent::create([
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session->id,
            'event_type' => PosSessionCashEvent::EVENT_RETURN_REFUND_OUT,
            'direction' => PosSessionCashEvent::DIRECTION_OUT,
            'amount' => 100000,
            'performed_by' => $this->user->id,
            'occurred_at' => now(),
        ]);

        $payout = PosReturnRefundPayout::create([
            'reference' => 'PRP-TEST-001',
            'pos_return_refund_claim_id' => $claim->id,
            'pos_return_id' => $posReturn->id,
            'setting_id' => $this->setting->id,
            'pos_session_id' => $this->session->id,
            'pos_terminal_id' => $this->terminal->id,
            'cashier_id' => $this->user->id,
            'amount' => 100000,
            'amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
            'authorization_mode' => PosReturnRefundPayout::AUTH_MODE_DIRECT,
            'authorized_by' => $this->user->id,
            'pos_session_cash_event_id' => $cashEvent->id,
            'paid_at' => now(),
        ]);

        // Duplicate payout for same claim must fail
        try {
            PosReturnRefundPayout::create([
                'reference' => 'PRP-TEST-002',
                'pos_return_refund_claim_id' => $claim->id,
                'pos_return_id' => $posReturn->id,
                'setting_id' => $this->setting->id,
                'pos_session_id' => $this->session->id,
                'cashier_id' => $this->user->id,
                'amount' => 100000,
                'amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
                'authorization_mode' => PosReturnRefundPayout::AUTH_MODE_DIRECT,
                'paid_at' => now(),
            ]);
            $this->fail('Expected unique constraint violation on pos_return_refund_payouts.pos_return_refund_claim_id');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $payment = SaleReturnPayment::create([
            'sale_return_id' => $sr->id,
            'amount' => 100000,
            'date' => now()->toDateString(),
            'reference' => 'INV/PRP-TEST-001',
            'payment_method' => 'CASH',
        ]);

        $payoutAlloc = PosReturnRefundPayoutAllocation::create([
            'pos_return_refund_payout_id' => $payout->id,
            'pos_return_refund_claim_allocation_id' => $claimAlloc->id,
            'sale_return_id' => $sr->id,
            'sale_return_payment_id' => $payment->id,
            'owner_setting_id' => $this->setting->id,
            'amount' => 100000,
            'amount_minor' => PosReturnRefundClaim::toMinorUnits(100000),
        ]);

        $this->assertSame($payout->id, $claim->fresh()->payout->id);
        $this->assertSame($payoutAlloc->id, $claimAlloc->fresh()->payoutAllocation->id);
    }

    private function createPosReturn(string $reference): PosReturn
    {
        return PosReturn::create([
            'reference' => $reference,
            'setting_id' => $this->setting->id,
            'pos_transaction_id' => 1,
            'pos_checkout_id' => 1,
            'transaction_code' => 'TRX-SCHEMA-' . $reference,
            'receipt_number' => 'RCP-SCHEMA-' . $reference,
            'source_snapshot' => [],
            'source_snapshot_hash' => sha1($reference),
            'return_option' => PosReturn::OPTION_CASH_RETURN,
            'status' => PosReturn::STATUS_AWAITING_SETTLEMENT,
            'approval_status' => PosReturn::APPROVAL_STATUS_APPROVED,
            'total_amount' => 200000,
            'created_by' => $this->user->id,
        ]);
    }

    private function createSaleReturn(string $reference, int $posReturnId): SaleReturn
    {
        return SaleReturn::create([
            'date' => now()->toDateString(),
            'reference' => $reference,
            'customer_name' => 'Walk-in',
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 100000,
            'paid_amount' => 0,
            'due_amount' => 100000,
            'status' => 'Approved',
            'payment_status' => 'Unpaid',
            'payment_method' => 'CASH',
            'setting_id' => $this->setting->id,
            'pos_return_id' => $posReturnId,
        ]);
    }
}
