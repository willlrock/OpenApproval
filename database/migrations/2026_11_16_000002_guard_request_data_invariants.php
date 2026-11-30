<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CHECKS = [
        'approval_requests' => [
            'approval_requests_known_status' => "status IN ('draft', 'pending_approval', 'approval_paused', 'revision_requested', 'pending_supply', 'approved', 'rejected', 'paid', 'cancelled')",
            'approval_requests_known_type' => "type IN ('approval', 'supply', 'management_document')",
            'approval_requests_nonnegative_total' => "total_price >= 0 AND total_price <> 'NaN'::numeric",
        ],
        'request_items' => [
            'request_items_positive_quantity' => "quantity > 0 AND quantity <> 'NaN'::numeric",
            'request_items_nonnegative_prices' => "price_per_unit >= 0 AND price_per_unit <> 'NaN'::numeric AND total_price >= 0 AND total_price <> 'NaN'::numeric",
        ],
        'request_tranches' => [
            'request_tranches_nonnegative_amount' => "amount >= 0 AND amount <> 'NaN'::numeric",
        ],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $this->assertExistingRows();

        DB::statement("SET LOCAL lock_timeout TO '2s'");
        foreach (self::CHECKS as $table => $checks) {
            foreach ($checks as $name => $expression) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression}) NOT VALID");
            }
        }

        // Preserve existing zero amounts as financial history while preventing new ones.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_new_zero_tranche_amount() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog AS $$
            BEGIN
                RAISE EXCEPTION 'New tranche amount must be greater than zero' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER request_tranches_no_zero_insert BEFORE INSERT ON request_tranches
                FOR EACH ROW WHEN (NEW.amount = 0)
                EXECUTE FUNCTION reject_new_zero_tranche_amount();
            CREATE TRIGGER request_tranches_no_zero_update BEFORE UPDATE OF amount ON request_tranches
                FOR EACH ROW WHEN (NEW.amount = 0 AND OLD.amount IS DISTINCT FROM NEW.amount)
                EXECUTE FUNCTION reject_new_zero_tranche_amount();
            SQL);
    }

    public function assertExistingRows(): void
    {
        $invalid = [];
        foreach (self::CHECKS as $table => $checks) {
            $columns = [];
            foreach ($checks as $name => $expression) {
                $columns[] = "COUNT(*) FILTER (WHERE ({$expression}) IS FALSE) AS {$name}";
            }
            foreach ((array) DB::table($table)->selectRaw(implode(', ', $columns))->first() as $name => $count) {
                if ((int) $count > 0) {
                    $invalid[] = "{$name}={$count}";
                }
            }
        }
        if ($invalid !== []) {
            throw new RuntimeException('Preflight rejected existing rows: '.implode(', ', $invalid).'. Review the original records before applying this migration.');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('DROP TRIGGER request_tranches_no_zero_update ON request_tranches');
        DB::statement('DROP TRIGGER request_tranches_no_zero_insert ON request_tranches');
        DB::statement('DROP FUNCTION reject_new_zero_tranche_amount()');
        foreach (self::CHECKS as $table => $checks) {
            foreach (array_keys($checks) as $name) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
            }
        }
    }
};
