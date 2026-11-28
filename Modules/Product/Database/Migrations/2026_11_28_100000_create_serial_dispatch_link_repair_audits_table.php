<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serial_dispatch_link_repair_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_serial_number_id')->index('serial_dispatch_repair_serial_idx');
            $table->string('serial_number');
            $table->unsignedBigInteger('old_dispatch_detail_id');
            $table->unsignedBigInteger('new_dispatch_detail_id')->nullable();
            $table->string('supporting_source_type');
            $table->unsignedBigInteger('supporting_source_id');
            $table->unsignedBigInteger('supporting_history_id')->nullable();
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('actor_identifier');
            $table->text('reason');
            $table->timestamp('repaired_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serial_dispatch_link_repair_audits');
    }
};
