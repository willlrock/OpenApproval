<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // An interrupted concurrent build can leave an unusable index behind.
            // Do not let IF NOT EXISTS silently accept it on a deployment retry.
            $index = DB::selectOne('SELECT CASE WHEN i.indisvalid THEN 1 ELSE 0 END AS valid
                FROM pg_index i
                JOIN pg_class c ON c.oid = i.indexrelid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = current_schema() AND c.relname = ?',
                ['request_tranches_approval_request_id_index']);
            if ($index && (int) $index->valid !== 1) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS request_tranches_approval_request_id_index');
            }
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS request_tranches_approval_request_id_index ON request_tranches (approval_request_id)');

            return;
        }

        Schema::table('request_tranches', function (Blueprint $table) {
            $table->index('approval_request_id');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS request_tranches_approval_request_id_index');

            return;
        }

        Schema::table('request_tranches', function (Blueprint $table) {
            $table->dropIndex(['approval_request_id']);
        });
    }
};
