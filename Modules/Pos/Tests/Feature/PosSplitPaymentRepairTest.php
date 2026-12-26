<?php

namespace Modules\Pos\Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Currency\Entities\Currency;
use Modules\People\Entities\Customer;
use Modules\Pos\Entities\PosCheckout;
use Modules\Pos\Entities\PosCheckoutPayment;
use Modules\Pos\Entities\PosCheckoutPaymentAllocation;
use Modules\Pos\Entities\PosCheckoutSale;
use Modules\Pos\Entities\PosOwnerPaymentTransfer;
use Modules\Pos\Entities\PosReturn;
use Modules\Pos\Entities\PosSession;
use Modules\Pos\Entities\PosSessionCashEvent;
use Modules\Pos\Entities\PosSplitPaymentRepairAudit;
use Modules\Pos\Entities\PosTerminal;
use Modules\Pos\Entities\PosTransaction;
use Modules\Pos\Services\PosSettlementProjectionService;
use Modules\Pos\Services\PosSplitPaymentRepairService;
use Modules\Sale\Entities\Sale;
use Modules\Sale\Entities\SalePayment;
use Modules\Sale\Entities\SalePaymentCreditApplication;
use Modules\Setting\Entities\Location;
use Modules\Setting\Entities\PaymentMethod;
use Modules\Setting\Entities\Setting;
use Tests\TestCase;

class PosSplitPaymentRepairTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMockingConsoleOutput();

        Currency::create([
            'currency_name' => 'Rupiah',
            'code' => 'IDR',
            'symbol' => 'Rp',
            'thousand_separator' => '.',
            'decimal_separator' => ',',
            'exchange_rate' => 1,
        ]);
    }

    public function test_dry_run_audit_classifies_pos_16924_positive_total_zero_alloc_and_clean_controls_without_writes(): void
    {
        $env = $this->createBaseEnvironment();

        // 1. POS 16924-shaped fixture: Rp13,100,000 + Rp0 free accessory, Rp1,000,000 DP, placeholder-zero allocations
        $fx16924 = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 13100000,
            'sale_b_total' => 0,
            'payments' => [
                ['method' => $env['cash'], 'amount' => 1000000],
            ],
            'placeholder_zero_allocations' => true,
            'is_debt' => true,
            'posted_at' => '2026-04-10 10:00:00',
        ]);

        // 2. Positive-total zero-allocation candidate: Sale A Rp1,000,000, Sale B Rp50,000 (0 allocated, inherited Rp500,000)
        $fxPosZero = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 1000000,
            'sale_b_total' => 50000,
            'payments' => [
                ['method' => $env['cash'], 'amount' => 500000],
            ],
            'placeholder_zero_allocations' => false,
            'is_debt' => true,
            'posted_at' => '2026-04-15 12:00:00',
        ]);

        // 3. Clean control: properly split, zero-allocation Sale B has NO SalePayment
        $fxClean = $this->createCleanSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [
                ['method' => $env['cash'], 'amount' => 100000],
            ],
            'is_debt' => true,
            'posted_at' => '2026-04-20 09:00:00',
        ]);

        // 4. Archived child Sale candidate must remain visible in dry-run
        $fxArchived = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 400000,
            'sale_b_total' => 0,
            'payments' => [
                ['method' => $env['cash'], 'amount' => 100000],
            ],
            'is_debt' => true,
            'archive_sale_b' => true,
            'posted_at' => '2026-04-25 14:00:00',
        ]);

        // Run CLI dry-run with bounded chunk=2 and --json
        $exitCode = Artisan::call('pos:repair-split-payments', [
            '--chunk' => 2,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $rawOutput = Artisan::output();
        $report = json_decode($rawOutput, true);
        $this->assertIsArray($report, 'Invalid JSON output: ' . $rawOutput);
        $this->assertSame('dry-run', $report['mode']);
        $this->assertSame(4, $report['summary']['scanned_checkouts']);
        $this->assertSame(3, $report['summary']['classifications']['verified-repairable']);
        $this->assertSame(1, $report['summary']['classifications']['clean']);
        $this->assertSame(0, $report['summary']['classifications']['manual-review']);
        $this->assertSame(3, $report['summary']['verified_repairable_checkouts']);
        $this->assertSame(3, $report['summary']['verified_repairable_payments']);
        $this->assertSame(2, $report['summary']['zero_total_candidate_sales']);
        $this->assertSame(1, $report['summary']['positive_total_zero_alloc_candidate_sales']);

        // Verify POS 16924 exposes PLACEHOLDER_ZERO_ALLOCATIONS inconsistency and exact payment ID
        $item16924 = collect($report['items'])->firstWhere('pos_transaction_id', $fx16924['transaction']->id);
        $this->assertNotNull($item16924);
        $this->assertSame('verified-repairable', $item16924['classification']);
        $this->assertSame('PLACEHOLDER_ZERO_ALLOCATIONS', $item16924['evidence_inconsistencies'][0]['code']);
        $this->assertCount(1, $item16924['proposed_invalidations']);
        $this->assertSame($fx16924['erroneous_payments'][0]->id, $item16924['proposed_invalidations'][0]['sale_payment_id']);
        $this->assertEquals(2000000.0, $item16924['current_summary']['effective_paid']);
        $this->assertEquals(1000000.0, $item16924['proposed_summary']['effective_paid']);
        $this->assertEquals(12100000.0, $item16924['proposed_summary']['live_due']);
        $this->assertSame('Partial', $item16924['proposed_summary']['payment_status']);

        // Verify inclusive date filters (--from / --to)
        Artisan::call('pos:repair-split-payments', [
            '--from' => '2026-04-15',
            '--to' => '2026-04-20',
            '--json' => true,
        ]);
        $dateReport = json_decode(Artisan::output(), true);
        $this->assertSame(2, $dateReport['summary']['scanned_checkouts']);
        $this->assertSame(1, $dateReport['summary']['classifications']['verified-repairable']);
        $this->assertSame(1, $dateReport['summary']['classifications']['clean']);

        // Verify zero business or audit DB writes occurred
        $this->assertSame(0, PosSplitPaymentRepairAudit::query()->count());
        $this->assertSame(0, SalePayment::query()->where('status', SalePayment::STATUS_INVALIDATED)->count());
    }

    public function test_classifier_blocks_amount_timestamp_only_false_positives_and_contradictory_provenance(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        // False positive: zero-total Sale B has an active payment with matching amount/date,
        // but NO persisted checkout-origin link (sale_payment_id is NULL)
        $fxUnlinked = $this->createCleanSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        SalePayment::query()->create([
            'sale_id' => $fxUnlinked['sale_b']->id,
            'amount' => 100000,
            'date' => now()->toDateString(),
            'reference' => $fxUnlinked['sale_b']->reference,
            'payment_method' => 'CASH',
            'payment_method_id' => $env['cash']->id,
            'status' => SalePayment::STATUS_ACTIVE,
        ]);

        $evalUnlinked = $service->planByTransaction($fxUnlinked['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalUnlinked['classification']);
        $this->assertContains('MISSING_CHECKOUT_PAYMENT_PROVENANCE', $evalUnlinked['blocking_reasons']);

        // Contradictory provenance: split_summary disagrees with pos_checkout_sales
        $fxContra = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        $badSummary = $fxContra['checkout']->split_summary;
        $badSummary['groups'][1]['paid_total'] = 50000;
        $fxContra['checkout']->update(['split_summary' => $badSummary]);

        $evalContra = $service->planByTransaction($fxContra['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalContra['classification']);
        $this->assertContains('CONTRADICTORY_SPLIT_SUMMARY', $evalContra['blocking_reasons']);
    }

    public function test_dependency_checks_block_returns_credits_transfers_monetary_drift_and_allow_independent_later_collection(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        // 1. POS Return blocks repair
        $fxRet = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        DB::table('pos_returns')->insert([
            'setting_id' => $env['settingA']->id,
            'pos_transaction_id' => $fxRet['transaction']->id,
            'pos_checkout_id' => $fxRet['checkout']->id,
            'transaction_code' => $fxRet['transaction']->code,
            'receipt_number' => $fxRet['checkout']->receipt_number,
            'reference' => 'PRET-BLOCK-1',
            'status' => 'completed',
            'approval_status' => 'approved',
            'return_option' => 'cash_return',
            'total_amount' => 10000,
            'is_reversed' => false,
            'source_snapshot' => json_encode([]),
            'source_snapshot_hash' => hash('sha256', '[]'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $evalRet = $service->planByTransaction($fxRet['transaction']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalRet['classification']);
        $this->assertContains('HAS_POS_OR_SALE_RETURNS', $evalRet['blocking_reasons']);

        // 2. Credit application blocks repair
        $fxCred = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        $otherSaleReturnId = DB::table('sale_returns')->insertGetId([
            'date' => now()->toDateString(),
            'reference' => 'SLRN-CRED-BLOCK-1',
            'customer_id' => $env['customer']->id,
            'customer_name' => $env['customer']->customer_name,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 5000,
            'paid_amount' => 0,
            'due_amount' => 5000,
            'status' => 'Completed',
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'setting_id' => $env['settingA']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $creditId = DB::table('customer_credits')->insertGetId([
            'customer_id' => $env['customer']->id,
            'sale_return_id' => $otherSaleReturnId,
            'amount' => 5000,
            'remaining_amount' => 0,
            'status' => 'used',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_payment_credit_applications')->insert([
            'sale_payment_id' => $fxCred['legit_payments'][0]->id,
            'customer_credit_id' => $creditId,
            'amount' => 5000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $evalCred = $service->planByTransaction($fxCred['transaction']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalCred['classification']);
        $this->assertContains('HAS_CREDIT_APPLICATIONS', $evalCred['blocking_reasons']);

        // 3. Owner payment transfer blocks repair
        $fxTrans = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        PosOwnerPaymentTransfer::query()->create([
            'execution_key' => 'EXEC-BLOCK-1',
            'pos_transaction_id' => $fxTrans['transaction']->id,
            'pos_checkout_id' => $fxTrans['checkout']->id,
            'pos_return_id' => 999,
            'sale_return_detail_id' => 999,
            'source_sale_id' => $fxTrans['sale_a']->id,
            'replacement_sale_id' => $fxTrans['sale_b']->id,
            'original_sale_payment_id' => $fxTrans['legit_payments'][0]->id,
            'payment_method' => 'CASH',
            'amount' => 10000,
            'amount_minor' => 1000000,
        ]);
        $evalTrans = $service->planByTransaction($fxTrans['transaction']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalTrans['classification']);
        $this->assertContains('HAS_OWNER_PAYMENT_TRANSFERS', $evalTrans['blocking_reasons']);

        // 4. Monetary drift on Sale blocks repair
        $fxDrift = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);
        $fxDrift['sale_a']->update(['total_amount' => 450000]);
        $evalDrift = $service->planByTransaction($fxDrift['transaction']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $evalDrift['classification']);
        $this->assertContains('MONETARY_DRIFT_ON_SALE', $evalDrift['blocking_reasons']);

        // 5. Independently traceable later collection on positive-total zero-allocation Sale is RETAINED while erroneous row is invalidated
        $fxLater = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 1000000,
            'sale_b_total' => 200000,
            'payments' => [['method' => $env['cash'], 'amount' => 300000]],
            'is_debt' => true,
            'posted_at' => '2026-04-01 10:00:00',
        ]);
        $laterPayment = SalePayment::query()->create([
            'sale_id' => $fxLater['sale_b']->id,
            'amount' => 50000,
            'date' => '2026-04-05',
            'reference' => 'KASBON-COL-001',
            'payment_method' => 'CASH',
            'payment_method_id' => $env['cash']->id,
            'status' => SalePayment::STATUS_ACTIVE,
        ]);
        $laterPayment->forceFill(['created_at' => '2026-04-05 11:00:00'])->save();

        $evalLater = $service->planByTransaction($fxLater['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_VERIFIED_REPAIRABLE, $evalLater['classification']);
        $this->assertCount(1, $evalLater['proposed_invalidations']);
        $this->assertSame($fxLater['erroneous_payments'][0]->id, $evalLater['proposed_invalidations'][0]['sale_payment_id']);
        $retainedIds = array_column($evalLater['retained_payments'], 'sale_payment_id');
        $this->assertContains($fxLater['legit_payments'][0]->id, $retainedIds);
        $this->assertContains($laterPayment->id, $retainedIds);

        // Apply and verify later collection survives
        $applied = $service->apply(
            $fxLater['transaction']->id,
            $env['settingA']->id,
            $env['actor']->id,
            'Invalidate inherited payment while preserving later collection',
            $evalLater['evidence_fingerprint']
        );
        $this->assertTrue($applied['applied']);
        $this->assertSame(SalePayment::STATUS_INVALIDATED, $fxLater['erroneous_payments'][0]->fresh()->status);
        $this->assertSame(SalePayment::STATUS_ACTIVE, $laterPayment->fresh()->status);
        $this->assertEquals(50000.0, (float) $fxLater['sale_b']->fresh()->paid_amount);
        $this->assertEquals(150000.0, (float) $fxLater['sale_b']->fresh()->due_amount);
        $this->assertSame('PARTIAL', strtoupper((string) $fxLater['sale_b']->fresh()->payment_status));

        // Rerunning preview AND apply on this positive-total Sale with retained later collection
        // MUST report already-repaired (NOT LINKED_PAYMENT_NOT_ACTIVE or POST_REPAIR_ANOMALY)
        $rePreview = $service->planByTransaction($fxLater['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_ALREADY_REPAIRED, $rePreview['classification']);
        $this->assertSame([], $rePreview['blocking_reasons']);

        $reApply = $service->apply(
            $fxLater['transaction']->id,
            $env['settingA']->id,
            $env['actor']->id,
            'Rerun after repair with retained later collection',
            $evalLater['evidence_fingerprint']
        );
        $this->assertFalse($reApply['applied']);
        $this->assertTrue($reApply['already_repaired']);
        $this->assertSame(SalePayment::STATUS_ACTIVE, $laterPayment->fresh()->status);
    }

    public function test_contradictory_or_missing_persisted_payment_links_require_manual_review(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        // Case 1: One snapshot's sale_payment_id points to a nonexistent payment ID while pos_checkout_sales has the real one
        $fxMissingLink = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 13100000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 1000000]],
            'placeholder_zero_allocations' => true,
            'is_debt' => true,
        ]);
        $badResp = $fxMissingLink['checkout']->response_payload;
        $badResp['split_groups'][1]['sale_payment_id'] = 99999999;
        $fxMissingLink['checkout']->update(['response_payload' => $badResp]);

        $planMissing = $service->planByTransaction($fxMissingLink['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $planMissing['classification']);
        $this->assertContains('CONTRADICTORY_PAYMENT_LINKS', $planMissing['blocking_reasons']);

        // Case 2: stage_mappings contains a foreign payment ID belonging to Sale A instead of Sale B
        $fxForeignLink = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 13100000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 1000000]],
            'is_debt' => true,
        ]);
        $badSummary = $fxForeignLink['checkout']->split_summary;
        $badSummary['groups'][1]['stage_mappings'] = [1 => $fxForeignLink['legit_payments'][0]->id];
        $fxForeignLink['checkout']->update(['split_summary' => $badSummary]);

        $planForeign = $service->planByTransaction($fxForeignLink['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $planForeign['classification']);
        $this->assertContains('CONTRADICTORY_PAYMENT_LINKS', $planForeign['blocking_reasons']);
    }

    public function test_apply_validation_rejects_invalid_scopes_missing_metadata_and_stale_fingerprint_without_mutation(): void
    {
        $env = $this->createBaseEnvironment();
        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 13100000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 1000000]],
            'is_debt' => true,
        ]);
        $fx2 = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);

        // Missing --setting
        $this->assertSame(1, Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--transaction' => [$fx['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => 'test',
            '--expected-fingerprint' => 'abc',
        ]));

        // Multiple transactions rejected
        $this->assertSame(1, Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx['transaction']->id, $fx2['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => 'test',
            '--expected-fingerprint' => 'abc',
        ]));

        // Invalid actor rejected
        $this->assertSame(1, Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx['transaction']->id],
            '--actor' => 999999,
            '--reason' => 'test',
            '--expected-fingerprint' => 'abc',
        ]));

        // Missing reason rejected
        $this->assertSame(1, Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => '   ',
            '--expected-fingerprint' => 'abc',
        ]));

        // Stale / wrong fingerprint rejected
        $this->assertSame(1, Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => 'Valid reason',
            '--expected-fingerprint' => str_repeat('0', 64),
        ]));

        // Assert zero mutations occurred
        $this->assertSame(0, PosSplitPaymentRepairAudit::query()->count());
        $this->assertSame(SalePayment::STATUS_ACTIVE, $fx['erroneous_payments'][0]->fresh()->status);
    }

    public function test_apply_pos_16924_and_multi_method_pos_16750_preserves_immutable_facts_and_is_idempotent(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        // POS 16924 pattern (single entry in multi-payment + placeholder zero allocations + cash event)
        $fx16924 = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 13100000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 1000000]],
            'placeholder_zero_allocations' => true,
            'is_debt' => true,
        ]);

        // Snapshot immutable checkout facts before apply
        $checkoutBefore = $fx16924['checkout']->fresh()->toArray();
        $allocsBefore = PosCheckoutPaymentAllocation::query()->where('pos_checkout_id', $fx16924['checkout']->id)->get()->toArray();
        $cashEventsBefore = PosSessionCashEvent::query()->where('reference_id', $fx16924['checkout']->id)->get()->toArray();

        $plan16924 = $service->planByTransaction($fx16924['transaction']->id, $env['settingA']->id);
        $this->assertSame('verified-repairable', $plan16924['classification']);

        $exit = Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx16924['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => 'Repair POS 16924 inherited payment',
            '--expected-fingerprint' => $plan16924['evidence_fingerprint'],
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);

        $applyOut = json_decode(Artisan::output(), true);
        $this->assertTrue($applyOut['applied']);
        $this->assertSame([$fx16924['erroneous_payments'][0]->id], $applyOut['invalidated_payment_ids']);

        // Erroneous payment invalidated with identity & original amount preserved
        $errSp = $fx16924['erroneous_payments'][0]->fresh();
        $this->assertSame(SalePayment::STATUS_INVALIDATED, $errSp->status);
        $this->assertEquals(1000000.0, (float) $errSp->amount);
        $this->assertSame(PosSplitPaymentRepairAudit::INVALIDATION_SOURCE, $errSp->invalidation_source);
        $this->assertSame($applyOut['audit_id'], (int) $errSp->invalidation_source_id);
        $this->assertSame($env['actor']->id, (int) $errSp->invalidated_by);

        // Legitimate payment intact
        $legitSp = $fx16924['legit_payments'][0]->fresh();
        $this->assertSame(SalePayment::STATUS_ACTIVE, $legitSp->status);
        $this->assertEquals(1000000.0, (float) $legitSp->amount);

        // Zero-total Sale B is PAID with 0 paid/due; Sale A is PARTIAL with 1M paid / 12.1M due
        $this->assertSame('PAID', strtoupper((string) $fx16924['sale_b']->fresh()->payment_status));
        $this->assertEquals(0.0, (float) $fx16924['sale_b']->fresh()->paid_amount);
        $this->assertEquals(0.0, (float) $fx16924['sale_b']->fresh()->due_amount);

        $this->assertSame('PARTIAL', strtoupper((string) $fx16924['sale_a']->fresh()->payment_status));
        $this->assertEquals(1000000.0, (float) $fx16924['sale_a']->fresh()->paid_amount);
        $this->assertEquals(12100000.0, (float) $fx16924['sale_a']->fresh()->due_amount);

        // POS projection matches
        $proj = app(PosSettlementProjectionService::class)->project($fx16924['transaction']->fresh());
        $this->assertEquals(1000000.0, $proj['effective_paid']);
        $this->assertEquals(12100000.0, $proj['live_due']);
        $this->assertSame('Partial', $proj['payment_status']);

        // Immutable facts unchanged
        $this->assertSame($checkoutBefore['paid_total'], $fx16924['checkout']->fresh()->toArray()['paid_total']);
        $this->assertSame($checkoutBefore['response_payload'], $fx16924['checkout']->fresh()->toArray()['response_payload']);
        $this->assertSame($allocsBefore, PosCheckoutPaymentAllocation::query()->where('pos_checkout_id', $fx16924['checkout']->id)->get()->toArray());
        $this->assertSame($cashEventsBefore, PosSessionCashEvent::query()->where('reference_id', $fx16924['checkout']->id)->get()->toArray());

        // Second apply reports already-repaired without another audit or mutation
        $exit2 = Artisan::call('pos:repair-split-payments', [
            '--apply' => true,
            '--setting' => $env['settingA']->id,
            '--transaction' => [$fx16924['transaction']->id],
            '--actor' => $env['actor']->id,
            '--reason' => 'Rerun check',
            '--expected-fingerprint' => $plan16924['evidence_fingerprint'],
            '--json' => true,
        ]);
        $this->assertSame(0, $exit2);
        $rerunOut = json_decode(Artisan::output(), true);
        $this->assertFalse($rerunOut['applied']);
        $this->assertTrue($rerunOut['already_repaired']);
        $this->assertSame(1, PosSplitPaymentRepairAudit::query()->where('pos_checkout_id', $fx16924['checkout']->id)->count());

        // POS 16750 multi-method pattern: 2 payment methods (Transfer + Cash) both explicitly linked via stage_mappings on zero-total Sale B
        $fx16750 = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 2500000,
            'sale_b_total' => 0,
            'payments' => [
                ['method' => $env['transfer'], 'amount' => 1500000],
                ['method' => $env['cash'], 'amount' => 1000000],
            ],
            'include_stage_mappings' => true,
            'is_debt' => false,
        ]);
        $plan16750 = $service->planByTransaction($fx16750['transaction']->id, $env['settingA']->id);
        $this->assertSame('verified-repairable', $plan16750['classification']);
        $this->assertCount(2, $plan16750['proposed_invalidations']);

        $applied16750 = $service->apply(
            $fx16750['transaction']->id,
            $env['settingA']->id,
            $env['actor']->id,
            'Repair multi-method POS 16750 pattern',
            $plan16750['evidence_fingerprint']
        );
        $this->assertTrue($applied16750['applied']);
        $this->assertCount(2, $applied16750['invalidated_payment_ids']);
        foreach ($fx16750['erroneous_payments'] as $ep) {
            $this->assertSame(SalePayment::STATUS_INVALIDATED, $ep->fresh()->status);
        }
        foreach ($fx16750['legit_payments'] as $lp) {
            $this->assertSame(SalePayment::STATUS_ACTIVE, $lp->fresh()->status);
        }
        $proj16750 = app(PosSettlementProjectionService::class)->project($fx16750['transaction']->fresh());
        $this->assertEquals(2500000.0, $proj16750['effective_paid']);
        $this->assertEquals(0.0, $proj16750['live_due']);
        $this->assertSame('Paid', $proj16750['payment_status']);
    }

    public function test_injected_failure_rolls_back_atomically_and_audit_uniqueness_enforced(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 1000000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 200000]],
            'is_debt' => true,
        ]);

        $plan = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id);

        // Inject failure right after invalidation, before commit
        $threw = false;
        try {
            $service->apply(
                $fx['transaction']->id,
                $env['settingA']->id,
                $env['actor']->id,
                'Injected failure rollback test',
                $plan['evidence_fingerprint'],
                static function (): void {
                    throw new \RuntimeException('Simulated reconciliation failure');
                }
            );
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertStringContainsString('Simulated reconciliation failure', $e->getMessage());
        }

        $this->assertTrue($threw);
        // Payment, Sale header, and audit table must be completely rolled back
        $this->assertSame(SalePayment::STATUS_ACTIVE, $fx['erroneous_payments'][0]->fresh()->status);
        $this->assertSame(0, PosSplitPaymentRepairAudit::query()->count());

        // Concurrent evidence change invalidates previously previewed fingerprint
        SalePayment::query()->create([
            'sale_id' => $fx['sale_a']->id,
            'amount' => 100000,
            'date' => now()->toDateString(),
            'reference' => 'CONCURRENT-COL-1',
            'payment_method' => 'CASH',
            'payment_method_id' => $env['cash']->id,
            'status' => SalePayment::STATUS_ACTIVE,
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('EVIDENCE_FINGERPRINT_MISMATCH');
        $service->apply(
            $fx['transaction']->id,
            $env['settingA']->id,
            $env['actor']->id,
            'Stale fingerprint after concurrent payment',
            $plan['evidence_fingerprint']
        );
    }

    public function test_unlinked_multi_method_payment_without_stage_mappings_requires_manual_review(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        // Two payments on Sale B with matching reference, timestamp, method, and amount,
        // but ONLY the second payment is linked via pos_checkout_sales.sale_payment_id (no stage_mappings).
        // Automatic repair MUST refuse because the first row lacks explicit persisted checkout provenance.
        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 2500000,
            'sale_b_total' => 0,
            'payments' => [
                ['method' => $env['transfer'], 'amount' => 1500000],
                ['method' => $env['cash'], 'amount' => 1000000],
            ],
            'include_stage_mappings' => false,
            'is_debt' => false,
        ]);

        $plan = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $plan['classification']);
        $this->assertContains('UNLINKED_CHECKOUT_PAYMENT_ENTRIES', $plan['blocking_reasons']);
        $this->assertSame([], $plan['proposed_invalidations']);

        // Attempting to apply must be refused and leave both payments active
        try {
            $service->apply(
                $fx['transaction']->id,
                $env['settingA']->id,
                $env['actor']->id,
                'Should refuse unlinked multi-method',
                $plan['evidence_fingerprint']
            );
            $this->fail('Expected DomainException when applying manual-review unlinked multi-method checkout.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('UNLINKED_CHECKOUT_PAYMENT_ENTRIES', $e->getMessage());
        }

        foreach ($fx['erroneous_payments'] as $ep) {
            $this->assertSame(SalePayment::STATUS_ACTIVE, $ep->fresh()->status);
        }
    }

    public function test_archived_standalone_sale_return_blocks_automatic_repair(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 1000000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 200000]],
            'is_debt' => true,
        ]);

        // Create an ARCHIVED standalone SaleReturn on Sale A
        DB::table('sale_returns')->insert([
            'date' => now()->toDateString(),
            'reference' => 'SLRN-ARCHIVED-1',
            'sale_id' => $fx['sale_a']->id,
            'customer_id' => $env['customer']->id,
            'customer_name' => $env['customer']->customer_name,
            'tax_percentage' => 0,
            'tax_amount' => 0,
            'discount_percentage' => 0,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'total_amount' => 50000,
            'paid_amount' => 0,
            'due_amount' => 50000,
            'status' => 'Completed',
            'payment_status' => 'Unpaid',
            'payment_method' => 'Cash',
            'setting_id' => $env['settingA']->id,
            'archived_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id);
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_MANUAL_REVIEW, $plan['classification']);
        $this->assertContains('HAS_POS_OR_SALE_RETURNS', $plan['blocking_reasons']);
    }

    public function test_fingerprint_changes_and_apply_rejects_when_captured_payments_allocations_mappings_or_timestamps_change(): void
    {
        $env = $this->createBaseEnvironment();
        $service = app(PosSplitPaymentRepairService::class);

        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 1000000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 200000]],
            'placeholder_zero_allocations' => true,
            'is_debt' => true,
            'posted_at' => '2026-04-10 10:00:00',
        ]);

        $baselinePlan = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id);
        $baselineFp = $baselinePlan['evidence_fingerprint'];
        $this->assertSame(PosSplitPaymentRepairService::CLASSIFICATION_VERIFIED_REPAIRABLE, $baselinePlan['classification']);

        // 1. Mutating payment created_at timestamp must invalidate the preview fingerprint
        $errSp = $fx['erroneous_payments'][0];
        $origCreatedAt = $errSp->created_at;
        $errSp->forceFill(['created_at' => '2026-04-10 10:05:00'])->save();
        $fpAfterTs = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id)['evidence_fingerprint'];
        $this->assertNotSame($baselineFp, $fpAfterTs);

        // Apply with stale baseline fingerprint must be rejected
        try {
            $service->apply($fx['transaction']->id, $env['settingA']->id, $env['actor']->id, 'Stale ts', $baselineFp);
            $this->fail('Expected EVIDENCE_FINGERPRINT_MISMATCH after payment timestamp change.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('EVIDENCE_FINGERPRINT_MISMATCH', $e->getMessage());
        }
        $errSp->forceFill(['created_at' => $origCreatedAt])->save();

        // 2. Mutating captured PosCheckoutPayment reference must invalidate fingerprint
        $cp = PosCheckoutPayment::query()->where('pos_checkout_id', $fx['checkout']->id)->firstOrFail();
        $cp->update(['reference' => 'EDITED-REF']);
        $fpAfterCp = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id)['evidence_fingerprint'];
        $this->assertNotSame($baselineFp, $fpAfterCp);
        $cp->update(['reference' => null]);

        // 3. Mutating PosCheckoutPaymentAllocation row must invalidate fingerprint
        $alloc = PosCheckoutPaymentAllocation::query()->where('pos_checkout_id', $fx['checkout']->id)->firstOrFail();
        $alloc->update(['allocated_amount_minor_units' => 20000000]);
        $fpAfterAlloc = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id)['evidence_fingerprint'];
        $this->assertNotSame($baselineFp, $fpAfterAlloc);
        $alloc->update(['allocated_amount_minor_units' => 0]);

        // 4. Mutating PosCheckoutSale split mapping must invalidate fingerprint
        $cs = PosCheckoutSale::query()->where('pos_checkout_id', $fx['checkout']->id)->firstOrFail();
        $origLoc = $cs->source_location_id;
        $cs->update(['source_location_id' => $env['locB']->id]);
        $fpAfterMapping = $service->planByTransaction($fx['transaction']->id, $env['settingA']->id)['evidence_fingerprint'];
        $this->assertNotSame($baselineFp, $fpAfterMapping);
        $cs->update(['source_location_id' => $origLoc]);

        // Confirm payment remained untouched across all rejected attempts
        $this->assertSame(SalePayment::STATUS_ACTIVE, $errSp->fresh()->status);
    }

    public function test_audit_table_enforces_unique_checkout_correction_identity(): void
    {
        $env = $this->createBaseEnvironment();
        $fx = $this->createCorruptedSplitFixture($env, [
            'sale_a_total' => 500000,
            'sale_b_total' => 0,
            'payments' => [['method' => $env['cash'], 'amount' => 100000]],
            'is_debt' => true,
        ]);

        PosSplitPaymentRepairAudit::query()->create([
            'setting_id' => $env['settingA']->id,
            'pos_transaction_id' => $fx['transaction']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'actor_id' => $env['actor']->id,
            'reason' => 'First audit',
            'status' => PosSplitPaymentRepairAudit::STATUS_APPLIED,
            'fingerprint_version' => 'v1',
            'evidence_fingerprint' => str_repeat('a', 64),
            'affected_sale_ids' => [$fx['sale_a']->id, $fx['sale_b']->id],
            'invalidated_payment_ids' => [$fx['erroneous_payments'][0]->id],
            'retained_payment_ids' => [$fx['legit_payments'][0]->id],
            'evidence_payload' => [],
            'before_values' => [],
            'after_values' => [],
        ]);

        $this->expectException(QueryException::class);
        PosSplitPaymentRepairAudit::query()->create([
            'setting_id' => $env['settingA']->id,
            'pos_transaction_id' => $fx['transaction']->id,
            'pos_checkout_id' => $fx['checkout']->id,
            'actor_id' => $env['actor']->id,
            'reason' => 'Duplicate audit for same checkout',
            'status' => PosSplitPaymentRepairAudit::STATUS_APPLIED,
            'fingerprint_version' => 'v1',
            'evidence_fingerprint' => str_repeat('b', 64),
            'affected_sale_ids' => [$fx['sale_a']->id, $fx['sale_b']->id],
            'invalidated_payment_ids' => [$fx['erroneous_payments'][0]->id],
            'retained_payment_ids' => [$fx['legit_payments'][0]->id],
            'evidence_payload' => [],
            'before_values' => [],
            'after_values' => [],
        ]);
    }

    private function createBaseEnvironment(): array
    {
        $seq = $this->seq++;
        $settingA = Setting::query()->create([
            'company_name' => "Repair Owner A {$seq}",
            'company_email' => "ra{$seq}@example.com",
            'company_phone' => '0811000111',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'notification_email' => "ra{$seq}@example.com",
            'company_address' => 'Addr A',
            'footer_text' => 'Footer A',
            'document_prefix' => 'RPA',
            'sale_prefix_document' => 'SL',
            'is_pkp' => false,
        ]);
        $settingB = Setting::query()->create([
            'company_name' => "Repair Owner B {$seq}",
            'company_email' => "rb{$seq}@example.com",
            'company_phone' => '0822000222',
            'default_currency_id' => 1,
            'default_currency_position' => 'prefix',
            'notification_email' => "rb{$seq}@example.com",
            'company_address' => 'Addr B',
            'footer_text' => 'Footer B',
            'document_prefix' => 'RPB',
            'sale_prefix_document' => 'SL',
            'is_pkp' => false,
        ]);

        $locA = Location::query()->create(['name' => "RLoc A {$seq}", 'setting_id' => $settingA->id]);
        $locB = Location::query()->create(['name' => "RLoc B {$seq}", 'setting_id' => $settingB->id]);

        $customer = Customer::query()->create([
            'customer_name' => "Cust {$seq}",
            'customer_email' => "rcust{$seq}@example.com",
            'customer_phone' => '0899111222',
            'city' => 'Jakarta',
            'country' => 'ID',
            'address' => 'Jl Repair',
            'is_active' => true,
            'setting_id' => $settingA->id,
        ]);

        $actor = User::factory()->create([
            'name' => "Repair Actor {$seq}",
            'email' => "actor{$seq}@example.com",
            'is_active' => 1,
        ]);

        $terminal = PosTerminal::query()->create([
            'setting_id' => $settingA->id,
            'name' => "RTerm {$seq}",
            'code' => "RTRM{$seq}",
            'is_active' => true,
        ]);

        $session = PosSession::query()->create([
            'setting_id' => $settingA->id,
            'terminal_id' => $terminal->id,
            'cashier_user_id' => $actor->id,
            'status' => PosSession::STATUS_OPEN,
            'opening_float' => 100000,
            'expected_cash_total' => 100000,
            'opened_at' => now(),
        ]);

        $cashCoa = DB::table('chart_of_accounts')->insertGetId([
            'name' => "RCOA CASH {$seq}",
            'account_number' => "RCOA-C-{$seq}",
            'category' => 'Kas & Bank',
            'setting_id' => $settingA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $trfCoa = DB::table('chart_of_accounts')->insertGetId([
            'name' => "RCOA TRF {$seq}",
            'account_number' => "RCOA-T-{$seq}",
            'category' => 'Kas & Bank',
            'setting_id' => $settingA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cash = PaymentMethod::query()->create([
            'name' => "CASH {$seq}",
            'coa_id' => $cashCoa,
            'is_cash' => true,
            'requires_reference' => false,
        ]);
        $transfer = PaymentMethod::query()->create([
            'name' => "TRANSFER {$seq}",
            'coa_id' => $trfCoa,
            'is_cash' => false,
            'requires_reference' => true,
        ]);

        return [
            'settingA' => $settingA,
            'settingB' => $settingB,
            'locA' => $locA,
            'locB' => $locB,
            'customer' => $customer,
            'actor' => $actor,
            'terminal' => $terminal,
            'session' => $session,
            'cash' => $cash,
            'transfer' => $transfer,
        ];
    }

    private function createCorruptedSplitFixture(array $env, array $opts): array
    {
        return $this->buildSplitFixture($env, $opts, true);
    }

    private function createCleanSplitFixture(array $env, array $opts): array
    {
        return $this->buildSplitFixture($env, $opts, false);
    }

    private function buildSplitFixture(array $env, array $opts, bool $injectInheritedBug): array
    {
        $seq = $this->seq++;
        $saleATotal = (float) ($opts['sale_a_total'] ?? 1000000);
        $saleBTotal = (float) ($opts['sale_b_total'] ?? 0);
        $grandTotal = $saleATotal + $saleBTotal;
        $paymentsSpec = $opts['payments'];
        $totalPaid = array_sum(array_column($paymentsSpec, 'amount'));
        $isDebt = (bool) ($opts['is_debt'] ?? false);
        $postedAt = $opts['posted_at'] ?? now()->toDateTimeString();
        $placeholderZero = (bool) ($opts['placeholder_zero_allocations'] ?? false);
        $archiveSaleB = (bool) ($opts['archive_sale_b'] ?? false);

        $saleA = Sale::query()->create([
            'date' => substr($postedAt, 0, 10),
            'due_date' => substr($postedAt, 0, 10),
            'reference' => "SL-A-{$seq}",
            'customer_id' => $env['customer']->id,
            'customer_name' => $env['customer']->customer_name,
            'total_amount' => $saleATotal,
            'paid_amount' => $totalPaid,
            'due_amount' => max(0, $saleATotal - $totalPaid),
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => ($saleATotal - $totalPaid) <= 0 ? 'PAID' : 'PARTIAL',
            'setting_id' => $env['settingA']->id,
            'payment_method' => 'CASH',
        ]);

        $saleB = Sale::query()->create([
            'date' => substr($postedAt, 0, 10),
            'due_date' => substr($postedAt, 0, 10),
            'reference' => "SL-B-{$seq}",
            'customer_id' => $env['customer']->id,
            'customer_name' => $env['customer']->customer_name,
            'total_amount' => $saleBTotal,
            'paid_amount' => $injectInheritedBug ? $totalPaid : 0,
            'due_amount' => $injectInheritedBug ? max(0, $saleBTotal - $totalPaid) : $saleBTotal,
            'status' => Sale::STATUS_DISPATCHED,
            'payment_status' => $saleBTotal <= 0 ? 'UNPAID' : ($injectInheritedBug ? 'PAID' : 'UNPAID'),
            'setting_id' => $env['settingB']->id,
            'payment_method' => 'DEBT',
        ]);

        $legitPayments = [];
        foreach ($paymentsSpec as $idx => $ps) {
            $sp = SalePayment::query()->create([
                'sale_id' => $saleA->id,
                'amount' => $ps['amount'],
                'date' => substr($postedAt, 0, 10),
                'reference' => $saleA->reference,
                'payment_method' => strtoupper($ps['method']->name),
                'payment_method_id' => $ps['method']->id,
                'status' => SalePayment::STATUS_ACTIVE,
            ]);
            $sp->forceFill(['created_at' => $postedAt])->save();
            $legitPayments[] = $sp;
        }

        $erroneousPayments = [];
        if ($injectInheritedBug) {
            foreach ($paymentsSpec as $idx => $ps) {
                $sp = SalePayment::query()->create([
                    'sale_id' => $saleB->id,
                    'amount' => $ps['amount'],
                    'date' => substr($postedAt, 0, 10),
                    'reference' => $saleB->reference,
                    'payment_method' => strtoupper($ps['method']->name),
                    'payment_method_id' => $ps['method']->id,
                    'status' => SalePayment::STATUS_ACTIVE,
                ]);
                $sp->forceFill(['created_at' => $postedAt])->save();
                $erroneousPayments[] = $sp;
            }
        }

        if ($archiveSaleB) {
            $saleB->forceFill(['archived_at' => now()])->save();
        }

        $splitKeyA = "S{$env['settingA']->id}:L{$env['locA']->id}:NON_TAX";
        $splitKeyB = "S{$env['settingB']->id}:L{$env['locB']->id}:NON_TAX";

        $lastLegitId = $legitPayments !== [] ? (int) end($legitPayments)->id : 0;
        $lastErrId = $erroneousPayments !== [] ? (int) end($erroneousPayments)->id : 0;
        $includeStageMappings = (bool) ($opts['include_stage_mappings'] ?? false);

        $legitStageMappings = [];
        $errStageMappings = [];
        if ($includeStageMappings) {
            foreach ($legitPayments as $idx => $sp) {
                $legitStageMappings[$idx + 1] = (int) $sp->id;
            }
            foreach ($erroneousPayments as $idx => $sp) {
                $errStageMappings[$idx + 1] = (int) $sp->id;
            }
        }

        $splitGroupsPayload = [
            [
                'split_key' => $splitKeyA,
                'source_setting_id' => $env['settingA']->id,
                'source_location_id' => $env['locA']->id,
                'tax_bucket' => 'NON_TAX',
                'sale_id' => $saleA->id,
                'sale_payment_id' => $lastLegitId,
                'stage_mappings' => $legitStageMappings,
                'grand_total' => $saleATotal,
                'paid_total' => $totalPaid,
            ],
            [
                'split_key' => $splitKeyB,
                'source_setting_id' => $env['settingB']->id,
                'source_location_id' => $env['locB']->id,
                'tax_bucket' => 'NON_TAX',
                'sale_id' => $saleB->id,
                'sale_payment_id' => $lastErrId,
                'stage_mappings' => $errStageMappings,
                'grand_total' => $saleBTotal,
                'paid_total' => 0.0,
            ],
        ];

        $checkout = PosCheckout::query()->create([
            'setting_id' => $env['settingA']->id,
            'pos_session_id' => $env['session']->id,
            'terminal_id' => $env['terminal']->id,
            'cashier_user_id' => $env['actor']->id,
            'customer_id' => $env['customer']->id,
            'status' => PosCheckout::STATUS_POSTED,
            'idempotency_key' => "repair-fx-{$seq}",
            'payload_hash' => hash('sha256', "repair-fx-{$seq}"),
            'subtotal' => $grandTotal,
            'discount_total' => 0,
            'tax_total' => 0,
            'grand_total' => $grandTotal,
            'paid_total' => $totalPaid,
            'change_total' => 0,
            'sale_id' => $saleA->id,
            'sale_payment_id' => $lastLegitId ?: null,
            'receipt_number' => "RCP-{$seq}",
            'split_summary' => [
                'group_count' => 2,
                'groups' => $splitGroupsPayload,
            ],
            'response_payload' => [
                'status' => PosCheckout::STATUS_POSTED,
                'split_groups' => $splitGroupsPayload,
                'payments' => array_map(static fn (array $ps): array => [
                    'payment_method_id' => $ps['method']->id,
                    'amount_minor_units' => (int) round($ps['amount'] * 100),
                    'reference' => null,
                ], $paymentsSpec),
            ],
            'metadata' => ['is_debt' => $isDebt],
            'finalized_at' => $postedAt,
        ]);

        $transaction = PosTransaction::query()->create([
            'setting_id' => $env['settingA']->id,
            'source_pos_session_id' => $env['session']->id,
            'code' => "POS-RPR-{$seq}",
            'status' => PosTransaction::STATUS_COMPLETED,
            'customer_id' => $env['customer']->id,
            'created_by' => $env['actor']->id,
            'owner_user_id' => $env['actor']->id,
            'last_saved_by' => $env['actor']->id,
            'completed_checkout_id' => $checkout->id,
        ]);
        $checkout->update(['pos_transaction_id' => $transaction->id]);

        PosCheckoutSale::query()->create([
            'pos_checkout_id' => $checkout->id,
            'split_key' => $splitKeyA,
            'source_setting_id' => $env['settingA']->id,
            'source_location_id' => $env['locA']->id,
            'tax_bucket' => 'NON_TAX',
            'sale_id' => $saleA->id,
            'sale_payment_id' => $lastLegitId ?: null,
            'subtotal' => $saleATotal,
            'tax_total' => 0,
            'grand_total' => $saleATotal,
            'paid_total' => $totalPaid,
        ]);
        PosCheckoutSale::query()->create([
            'pos_checkout_id' => $checkout->id,
            'split_key' => $splitKeyB,
            'source_setting_id' => $env['settingB']->id,
            'source_location_id' => $env['locB']->id,
            'tax_bucket' => 'NON_TAX',
            'sale_id' => $saleB->id,
            'sale_payment_id' => $lastErrId ?: null,
            'subtotal' => $saleBTotal,
            'tax_total' => 0,
            'grand_total' => $saleBTotal,
            'paid_total' => 0,
        ]);

        foreach ($paymentsSpec as $idx => $ps) {
            $cp = PosCheckoutPayment::query()->create([
                'pos_checkout_id' => $checkout->id,
                'payment_method_id' => $ps['method']->id,
                'amount_minor_units' => (int) round($ps['amount'] * 100),
                'reference' => null,
                'sequence_order' => $idx,
            ]);

            PosCheckoutPaymentAllocation::query()->create([
                'pos_checkout_id' => $checkout->id,
                'pos_checkout_payment_id' => $cp->id,
                'split_group_key' => $splitKeyA,
                'allocated_amount_minor_units' => $placeholderZero ? 0 : (int) round($ps['amount'] * 100),
            ]);
            PosCheckoutPaymentAllocation::query()->create([
                'pos_checkout_id' => $checkout->id,
                'pos_checkout_payment_id' => $cp->id,
                'split_group_key' => $splitKeyB,
                'allocated_amount_minor_units' => 0,
            ]);
        }

        PosSessionCashEvent::query()->create([
            'setting_id' => $env['settingA']->id,
            'pos_session_id' => $env['session']->id,
            'event_type' => PosSessionCashEvent::EVENT_CASH_SALE_IN,
            'direction' => PosSessionCashEvent::DIRECTION_IN,
            'amount' => $totalPaid,
            'reference_type' => 'pos_checkout',
            'reference_id' => $checkout->id,
            'performed_by' => $env['actor']->id,
            'occurred_at' => $postedAt,
        ]);

        return [
            'checkout' => $checkout,
            'transaction' => $transaction,
            'sale_a' => $saleA,
            'sale_b' => $saleB,
            'legit_payments' => $legitPayments,
            'erroneous_payments' => $erroneousPayments,
        ];
    }
}
