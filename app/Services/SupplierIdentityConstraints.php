<?php

namespace App\Services;

use App\Support\SupplierIdentitySql;
use App\Support\SupplierRules;
use DomainException;
use Illuminate\Support\Facades\DB;

class SupplierIdentityConstraints
{
    public const NAME_INDEX = 'suppliers_canonical_name_unique_v1';

    public const INN_INDEX = 'suppliers_canonical_inn_unique_v1';

    /** Read-only, including on legacy data. IDs identify conflicts without exporting supplier details. */
    public function report(): array
    {
        $connection = DB::connection();
        $nameSql = SupplierIdentitySql::expression($connection);
        $innSql = SupplierIdentitySql::expression($connection, true);
        $groups = ['name' => [], 'inn' => []];
        $mismatches = [];
        $count = 0;
        foreach (DB::table('suppliers')->select(['id', 'name', 'inn'])
            ->selectRaw("$nameSql AS name_key, $innSql AS inn_key")->orderBy('id')->cursor() as $supplier) {
            $count++;
            $keys = ['name' => SupplierRules::nameKey($supplier->name), 'inn' => SupplierRules::innKey($supplier->inn)];
            foreach ($keys as $field => $key) {
                if ($key !== $supplier->{$field.'_key'}) {
                    $mismatches[] = ['id' => $supplier->id, 'field' => $field];
                }
                if ($field === 'name' || $key !== '') {
                    $groups[$field][$key][] = $supplier->id;
                }
            }
        }
        $collisions = [];
        foreach ($groups as $field => $identities) {
            foreach ($identities as $ids) {
                if (count($ids) > 1) {
                    $collisions[] = ['field' => $field, 'ids' => $ids];
                }
            }
        }

        return ['rows' => $count, 'collisions' => $collisions, 'normalization_mismatches' => $mismatches];
    }

    /** Explicit maintenance action, never invoked by deployment or ordinary migrations. */
    public function install(): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new DomainException('Constraint installation requires PostgreSQL. The read-only check also supports SQLite.');
        }

        return DB::transaction(function () {
            DB::statement("SET LOCAL lock_timeout = '2s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
            app(ApprovalWorkflowLock::class)->acquire();
            // Includes bulk SQL/old workers: no writer can pass between checking and creating indexes.
            DB::statement('LOCK TABLE suppliers IN SHARE ROW EXCLUSIVE MODE');
            $report = $this->report();
            if ($report['collisions'] !== [] || $report['normalization_mismatches'] !== []) {
                throw new DomainException('Installation refused: resolve the IDs reported by suppliers:identity-check first. No supplier data was changed.');
            }
            foreach ([self::NAME_INDEX, self::INN_INDEX] as $index) {
                if (DB::selectOne('SELECT to_regclass(?) AS name', [$index])->name !== null) {
                    throw new DomainException('A target index name already exists. Review its definition before any further installation; no indexes were replaced.');
                }
            }
            $name = SupplierIdentitySql::expression(DB::connection());
            $inn = SupplierIdentitySql::expression(DB::connection(), true);
            DB::statement('CREATE UNIQUE INDEX '.self::NAME_INDEX." ON suppliers (($name))");
            DB::statement('CREATE UNIQUE INDEX '.self::INN_INDEX." ON suppliers (($inn)) WHERE ($inn) <> ''");

            return $report + ['installed' => [self::NAME_INDEX, self::INN_INDEX]];
        });
    }
}
