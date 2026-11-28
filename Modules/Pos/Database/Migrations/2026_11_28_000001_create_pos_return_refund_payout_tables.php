<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pos_return_refund_claims', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pos_return_id');
            $table->unsignedBigInteger('setting_id');
            $table->decimal('amount', 15, 2);
            $table->unsignedBigInteger('amount_minor');
            $table->decimal('debt_reduction_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('debt_reduction_minor')->default(0);
            $table->string('policy_version', 50)->default('deferred_cash_payout_v1');
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 32)->default('unpaid');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('pos_return_id', 'prrc_pos_return_unique');
            $table->index(['setting_id', 'status'], 'prrc_setting_status_idx');
            $table->index('approved_at', 'prrc_approved_at_idx');

            $table->foreign('pos_return_id', 'fk_prrc_pos_return')
                ->references('id')->on('pos_returns')->onDelete('cascade');
            $table->foreign('setting_id', 'fk_prrc_setting')
                ->references('id')->on('settings')->onDelete('restrict');
            $table->foreign('approved_by', 'fk_prrc_approved_by')
                ->references('id')->on('users')->onDelete('set null');
        });

        Schema::create('pos_return_refund_claim_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pos_return_refund_claim_id');
            $table->unsignedBigInteger('pos_return_id');
            $table->unsignedBigInteger('sale_return_id');
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->unsignedBigInteger('owner_setting_id')->nullable();
            $table->decimal('refund_amount', 15, 2);
            $table->unsignedBigInteger('refund_amount_minor');
            $table->decimal('debt_reduction_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('debt_reduction_minor')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['pos_return_refund_claim_id', 'sale_return_id'], 'prrca_claim_sale_return_unique');
            $table->unique('sale_return_id', 'prrca_sale_return_unique');
            $table->index('pos_return_id', 'prrca_pos_return_idx');
            $table->index('owner_setting_id', 'prrca_owner_setting_idx');

            $table->foreign('pos_return_refund_claim_id', 'fk_prrca_claim')
                ->references('id')->on('pos_return_refund_claims')->onDelete('cascade');
            $table->foreign('pos_return_id', 'fk_prrca_pos_return')
                ->references('id')->on('pos_returns')->onDelete('cascade');
            $table->foreign('sale_return_id', 'fk_prrca_sale_return')
                ->references('id')->on('sale_returns')->onDelete('cascade');
            $table->foreign('owner_setting_id', 'fk_prrca_owner_setting')
                ->references('id')->on('settings')->onDelete('set null');
        });

        Schema::create('pos_return_refund_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 100)->unique();
            $table->unsignedBigInteger('pos_return_refund_claim_id');
            $table->unsignedBigInteger('pos_return_id');
            $table->unsignedBigInteger('setting_id');
            $table->unsignedBigInteger('pos_session_id');
            $table->unsignedBigInteger('pos_terminal_id')->nullable();
            $table->unsignedBigInteger('cashier_id');
            $table->decimal('amount', 15, 2);
            $table->unsignedBigInteger('amount_minor');
            $table->string('authorization_mode', 32);
            $table->unsignedBigInteger('authorized_by')->nullable();
            $table->unsignedBigInteger('pos_action_approval_request_id')->nullable();
            $table->unsignedBigInteger('pos_action_approval_token_id')->nullable();
            $table->unsignedBigInteger('pos_session_cash_event_id')->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->dateTime('paid_at');
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('pos_return_refund_claim_id', 'prrp_claim_unique');
            $table->unique('pos_return_id', 'prrp_pos_return_unique');
            $table->unique('pos_session_cash_event_id', 'prrp_cash_event_unique');
            $table->unique('idempotency_key', 'prrp_idempotency_unique');
            $table->index(['setting_id', 'paid_at'], 'prrp_setting_paid_at_idx');
            $table->index('pos_session_id', 'prrp_session_idx');
            $table->index('cashier_id', 'prrp_cashier_idx');

            $table->foreign('pos_return_refund_claim_id', 'fk_prrp_claim')
                ->references('id')->on('pos_return_refund_claims')->onDelete('restrict');
            $table->foreign('pos_return_id', 'fk_prrp_pos_return')
                ->references('id')->on('pos_returns')->onDelete('restrict');
            $table->foreign('setting_id', 'fk_prrp_setting')
                ->references('id')->on('settings')->onDelete('restrict');
            $table->foreign('pos_session_id', 'fk_prrp_session')
                ->references('id')->on('pos_sessions')->onDelete('restrict');
            $table->foreign('pos_terminal_id', 'fk_prrp_terminal')
                ->references('id')->on('pos_terminals')->onDelete('set null');
            $table->foreign('cashier_id', 'fk_prrp_cashier')
                ->references('id')->on('users')->onDelete('restrict');
            $table->foreign('authorized_by', 'fk_prrp_authorized_by')
                ->references('id')->on('users')->onDelete('set null');
            $table->foreign('pos_action_approval_request_id', 'fk_prrp_approval_request')
                ->references('id')->on('pos_action_approval_requests')->onDelete('set null');
            $table->foreign('pos_action_approval_token_id', 'fk_prrp_approval_token')
                ->references('id')->on('pos_action_approval_tokens')->onDelete('set null');
            $table->foreign('pos_session_cash_event_id', 'fk_prrp_cash_event')
                ->references('id')->on('pos_session_cash_events')->onDelete('set null');
        });

        Schema::create('pos_return_refund_payout_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pos_return_refund_payout_id');
            $table->unsignedBigInteger('pos_return_refund_claim_allocation_id');
            $table->unsignedBigInteger('sale_return_id');
            $table->unsignedBigInteger('sale_return_payment_id');
            $table->unsignedBigInteger('owner_setting_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();

            $table->unique('pos_return_refund_claim_allocation_id', 'prrpa_claim_alloc_unique');
            $table->unique('sale_return_payment_id', 'prrpa_sale_return_payment_unique');
            $table->index('pos_return_refund_payout_id', 'prrpa_payout_idx');
            $table->index('sale_return_id', 'prrpa_sale_return_idx');
            $table->index('owner_setting_id', 'prrpa_owner_setting_idx');

            $table->foreign('pos_return_refund_payout_id', 'fk_prrpa_payout')
                ->references('id')->on('pos_return_refund_payouts')->onDelete('cascade');
            $table->foreign('pos_return_refund_claim_allocation_id', 'fk_prrpa_claim_alloc')
                ->references('id')->on('pos_return_refund_claim_allocations')->onDelete('restrict');
            $table->foreign('sale_return_id', 'fk_prrpa_sale_return')
                ->references('id')->on('sale_returns')->onDelete('restrict');
            $table->foreign('sale_return_payment_id', 'fk_prrpa_sale_return_payment')
                ->references('id')->on('sale_return_payments')->onDelete('restrict');
            $table->foreign('owner_setting_id', 'fk_prrpa_owner_setting')
                ->references('id')->on('settings')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_return_refund_payout_allocations');
        Schema::dropIfExists('pos_return_refund_payouts');
        Schema::dropIfExists('pos_return_refund_claim_allocations');
        Schema::dropIfExists('pos_return_refund_claims');
    }
};
