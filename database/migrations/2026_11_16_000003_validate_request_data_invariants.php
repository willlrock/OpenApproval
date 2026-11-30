<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("SET LOCAL lock_timeout TO '2s'");
        DB::statement('ALTER TABLE approval_requests VALIDATE CONSTRAINT approval_requests_known_status, VALIDATE CONSTRAINT approval_requests_known_type, VALIDATE CONSTRAINT approval_requests_nonnegative_total');
        DB::statement('ALTER TABLE request_items VALIDATE CONSTRAINT request_items_positive_quantity, VALIDATE CONSTRAINT request_items_nonnegative_prices');
        DB::statement('ALTER TABLE request_tranches VALIDATE CONSTRAINT request_tranches_nonnegative_amount');
    }

    public function down(): void
    {
        // The preceding migration owns the constraints and removes them on rollback.
    }
};
