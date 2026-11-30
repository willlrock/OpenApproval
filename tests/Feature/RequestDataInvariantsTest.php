<?php

use App\Models\ApprovalRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('These constraints are PostgreSQL-specific.');
    }
    seedRoles();
    $this->request = ApprovalRequest::create([
        'name' => 'Constraint fixture', 'applicant_id' => makeUserWithRole('requester')->id,
        'project_id' => makeProject()->id, 'type' => 'management_document', 'status' => 'approval_paused',
    ]);
    $this->item = $this->request->items()->create(['name' => 'Zero-price item', 'quantity' => 0.125, 'price_per_unit' => 0, 'total_price' => 0]);
    $this->tranche = $this->request->tranches()->create(['amount' => 0.01]);
});

test('PostgreSQL rejects invalid request states and monetary data while preserving valid nulls and fractional quantities', function () {
    foreach ([
        ['approval_requests', $this->request->id, ['status' => 'invalid']],
        ['approval_requests', $this->request->id, ['type' => 'invalid']],
        ['approval_requests', $this->request->id, ['total_price' => -1]],
        ['request_items', $this->item->id, ['quantity' => 0]],
        ['request_items', $this->item->id, ['price_per_unit' => -1]],
        ['request_items', $this->item->id, ['total_price' => -1]],
        ['request_tranches', $this->tranche->id, ['amount' => 0]],
        ['request_tranches', $this->tranche->id, ['amount' => 'NaN']],
    ] as [$table, $id, $changes]) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->where('id', $id)->update($changes)))
            ->toThrow(QueryException::class, '23514');
    }
    expect($this->request->fresh()->total_price)->toBeNull()
        ->and($this->item->fresh()->quantity)->toBe(0.125)
        ->and($this->tranche->fresh()->amount)->toBe('0.01');
});

test('constraint preflight stops on historical invalid rows and rollback leaves valid newer states intact', function () {
    $migration = require database_path('migrations/2026_11_16_000002_guard_request_data_invariants.php');
    $migration->down();
    expect($this->request->fresh()->type)->toBe('management_document')
        ->and($this->request->fresh()->status)->toBe('approval_paused');
    $this->item->update(['quantity' => 0]);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'request_items_positive_quantity');
    expect($this->item->fresh()->quantity)->toBe(0.0);
});

test('historical rollbacks stop before losing modern request fields or state', function () {
    $statusMigration = require database_path('migrations/2026_03_23_032431_drop_status_check_constraint_on_approval_requests.php');
    $typeMigration = require database_path('migrations/2026_08_27_000001_add_management_document_fields_to_approval_requests.php');
    expect(fn () => $statusMigration->down())->toThrow(RuntimeException::class, 'legacy status constraint');
    expect(fn () => $typeMigration->down())->toThrow(RuntimeException::class, 'legacy request schema');
    expect(\Illuminate\Support\Facades\Schema::hasColumn('approval_requests', 'document_kind'))->toBeTrue()
        ->and($this->request->fresh()->type)->toBe('management_document');
});

test('deployment check reports all data violations before running pending migrations', function () {
    $name = '2026_11_16_000002_guard_request_data_invariants';
    $migration = require database_path("migrations/{$name}.php");
    $migration->down();
    DB::table('migrations')->where('migration', $name)->delete();
    $this->item->update(['quantity' => 0]);
    $this->tranche->update(['amount' => -1]);

    $this->artisan('deployment:migrate --check')
        ->expectsOutputToContain('request_items_positive_quantity=1, request_tranches_nonnegative_amount=1')
        ->assertFailed();
    $this->assertDatabaseMissing('migrations', ['migration' => $name]);
    expect($this->item->fresh()->quantity)->toBe(0.0);

    $this->item->update(['quantity' => 0.125]);
    $this->tranche->update(['amount' => 1]);
    $this->artisan('deployment:migrate --check')
        ->expectsOutputToContain('Existing request data passes')->assertSuccessful();
    $this->assertDatabaseMissing('migrations', ['migration' => $name]);
});

test('deployment preserves historical zero tranches and rejects all newly introduced zero amounts', function () {
    $guard = require database_path('migrations/2026_11_16_000002_guard_request_data_invariants.php');
    $validate = require database_path('migrations/2026_11_16_000003_validate_request_data_invariants.php');
    $guard->down();
    $this->tranche->update(['amount' => 0, 'status' => 'failed']);

    $guard->up();
    $validate->up();
    expect($this->tranche->fresh()->amount)->toBe('0.00')
        ->and($this->tranche->fresh()->status)->toBe('failed');
    $this->tranche->update(['comment' => 'Historical metadata']);
    expect(fn () => DB::transaction(fn () => $this->request->tranches()->create(['amount' => 0])))
        ->toThrow(QueryException::class, '23514');
    $this->tranche->update(['amount' => 1]);
    expect(fn () => DB::transaction(fn () => $this->tranche->update(['amount' => 0])))
        ->toThrow(QueryException::class, '23514');
    expect($this->tranche->fresh()->amount)->toBe('1.00');
});
