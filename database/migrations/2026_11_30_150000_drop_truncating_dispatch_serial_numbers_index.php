<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // The optional search index casts the entire serial JSON to CHAR(255).
        // Larger serial lists fail on insert, preventing POS checkout completion.
        // Older MySQL/MariaDB deployments may never have created this index.
        $indexes = DB::select(
            'SHOW INDEX FROM `dispatch_details` WHERE Key_name = ?',
            ['idx_dispatch_details_serial_numbers']
        );

        if ($indexes !== []) {
            DB::statement('ALTER TABLE `dispatch_details` DROP INDEX `idx_dispatch_details_serial_numbers`');
        }
    }

    public function down(): void
    {
        // Do not restore an index that rejects valid serial lists. Recreating it
        // can also fail once longer lists have been stored after this fix.
    }
};
