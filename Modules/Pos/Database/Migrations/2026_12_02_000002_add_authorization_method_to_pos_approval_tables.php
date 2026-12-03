<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_action_approval_requests') && ! Schema::hasColumn('pos_action_approval_requests', 'authorization_method')) {
            Schema::table('pos_action_approval_requests', function (Blueprint $table) {
                $table->string('authorization_method', 20)->nullable()->after('decision_reason');
            });
        }

        if (Schema::hasTable('pos_supervisor_approvals') && ! Schema::hasColumn('pos_supervisor_approvals', 'authorization_method')) {
            Schema::table('pos_supervisor_approvals', function (Blueprint $table) {
                $table->string('authorization_method', 20)->nullable()->after('approval_result');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_action_approval_requests') && Schema::hasColumn('pos_action_approval_requests', 'authorization_method')) {
            Schema::table('pos_action_approval_requests', function (Blueprint $table) {
                $table->dropColumn('authorization_method');
            });
        }

        if (Schema::hasTable('pos_supervisor_approvals') && Schema::hasColumn('pos_supervisor_approvals', 'authorization_method')) {
            Schema::table('pos_supervisor_approvals', function (Blueprint $table) {
                $table->dropColumn('authorization_method');
            });
        }
    }
};
