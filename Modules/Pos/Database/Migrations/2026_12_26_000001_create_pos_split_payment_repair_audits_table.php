<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('pos_split_payment_repair_audits')) {
            Schema::create('pos_split_payment_repair_audits', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('setting_id')->index('pspra_setting_idx');
                $table->unsignedBigInteger('pos_transaction_id')->index('pspra_pos_trx_idx');
                $table->unsignedBigInteger('pos_checkout_id')->unique('pspra_checkout_unique');
                $table->unsignedBigInteger('actor_id')->index('pspra_actor_idx');
                $table->text('reason');
                $table->string('status', 32)->default('APPLIED');
                $table->string('fingerprint_version', 16)->default('v1');
                $table->string('evidence_fingerprint', 64)->index('pspra_fingerprint_idx');
                $table->json('affected_sale_ids');
                $table->json('invalidated_payment_ids');
                $table->json('retained_payment_ids');
                $table->json('evidence_payload');
                $table->json('before_values');
                $table->json('after_values');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('pos_split_payment_repair_audits') && DB::table('pos_split_payment_repair_audits')->exists()) {
            throw new \RuntimeException(
                'Rollback refused: pos_split_payment_repair_audits already holds committed repair audit history. Fix forward instead.'
            );
        }

        Schema::dropIfExists('pos_split_payment_repair_audits');
    }
};
