<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_supervisor_otp_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supervisor_id');
            $table->string('enrollment_fingerprint', 64);
            $table->unsignedBigInteger('last_accepted_step')->default(0);
            $table->timestamp('last_accepted_at')->nullable();
            $table->timestamps();

            $table->unique(['supervisor_id', 'enrollment_fingerprint'], 'pos_sup_otp_state_unique');
            $table->foreign('supervisor_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_supervisor_otp_states');
    }
};
