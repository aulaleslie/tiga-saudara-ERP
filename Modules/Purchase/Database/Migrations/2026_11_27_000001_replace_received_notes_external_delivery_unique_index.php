<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('received_notes')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS received_notes_po_external_unique');
            DB::statement(
                "CREATE UNIQUE INDEX IF NOT EXISTS received_notes_po_external_active_unique
                 ON received_notes (po_id, external_delivery_number)
                 WHERE status != 'CANCELLED' AND external_delivery_number IS NOT NULL"
            );

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (! Schema::hasColumn('received_notes', 'active_external_delivery_number')) {
                DB::statement(
                    "ALTER TABLE received_notes
                     ADD COLUMN active_external_delivery_number VARCHAR(255)
                     GENERATED ALWAYS AS (CASE WHEN status != 'CANCELLED' THEN external_delivery_number ELSE NULL END) VIRTUAL"
                );
            }

            if (! $this->mysqlIndexExists('received_notes', 'received_notes_po_external_active_unique')) {
                DB::statement(
                    'CREATE UNIQUE INDEX received_notes_po_external_active_unique
                     ON received_notes (po_id, active_external_delivery_number)'
                );
            }

            if ($this->mysqlIndexExists('received_notes', 'received_notes_po_external_unique')) {
                DB::statement('DROP INDEX received_notes_po_external_unique ON received_notes');
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('received_notes')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS received_notes_po_external_active_unique');
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS received_notes_po_external_unique
                 ON received_notes (po_id, external_delivery_number)'
            );

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (! $this->mysqlIndexExists('received_notes', 'received_notes_po_external_unique')) {
                DB::statement(
                    'CREATE UNIQUE INDEX received_notes_po_external_unique
                     ON received_notes (po_id, external_delivery_number)'
                );
            }

            if ($this->mysqlIndexExists('received_notes', 'received_notes_po_external_active_unique')) {
                DB::statement('DROP INDEX received_notes_po_external_active_unique ON received_notes');
            }

            if (Schema::hasColumn('received_notes', 'active_external_delivery_number')) {
                DB::statement('ALTER TABLE received_notes DROP COLUMN active_external_delivery_number');
            }
        }
    }

    private function mysqlIndexExists(string $table, string $indexName): bool
    {
        $rows = DB::select(
            "SHOW INDEX FROM `{$table}` WHERE Key_name = ?",
            [$indexName]
        );

        return count($rows) > 0;
    }
};
