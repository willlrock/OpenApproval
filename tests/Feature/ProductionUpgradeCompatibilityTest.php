<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('preserves existing data and legacy writes across the two production upgrade migrations', function () {
    seedRoles();
    $owner = makeUserWithRole('requester');
    $project = makeProject('Upgrade compatibility');
    $request = ApprovalRequest::create([
        'applicant_id' => $owner->id, 'project_id' => $project->id,
        'type' => 'approval', 'name' => 'Existing request', 'status' => 'pending_approval',
        'currency' => 'USD', 'total_price' => 100, 'revision' => 4,
    ]);
    $recovery = require database_path('migrations/2026_10_14_000001_add_approval_route_recovery.php');
    $notifications = require database_path('migrations/2026_10_15_000001_version_request_creation_notifications.php');
    // Reconstruct the schema used by the live release in this isolated test DB.
    $notifications->down();
    $recovery->down();
    DB::table('request_creation_notifications')->insert([
        'approval_request_id' => $request->id, 'created_at' => now(),
        'completed_steps' => '["applicant"]', 'delivered_at' => now(),
    ]);
    $recovery->up();
    $notifications->up();

    $upgraded = DB::table('approval_requests')->find($request->id);
    $notice = DB::table('request_creation_notifications')->where('approval_request_id', $request->id)->first();
    expect($upgraded->name)->toBe('Existing request')
        ->and((int) $upgraded->revision)->toBe(4)
        ->and((int) $upgraded->route_recovery_sequence)->toBe(0)
        ->and($upgraded->route_unavailable)->toBeNull()
        ->and($upgraded->route_draft)->toBeNull()
        ->and($upgraded->approval_paused_at)->toBeNull()
        ->and((int) $notice->revision)->toBe(4)
        ->and(json_decode($notice->completed_steps, true))->toBe(['applicant'])
        ->and($notice->delivered_at)->not->toBeNull();

    // Old workers omit the new fields while finishing jobs during activation.
    DB::table('approval_requests')->where('id', $request->id)->update(['name' => 'Legacy update']);
    DB::table('request_creation_notifications')->where('approval_request_id', $request->id)->delete();
    DB::table('request_creation_notifications')->insert(['approval_request_id' => $request->id, 'created_at' => now()]);
    expect(DB::table('approval_requests')->find($request->id)->name)->toBe('Legacy update')
        ->and((int) DB::table('request_creation_notifications')->where('approval_request_id', $request->id)->value('revision'))->toBe(1);
});

it('adds registration review fields without requiring them in existing accounts or legacy writes', function () {
    seedRoles();
    $migrationName = '2026_11_10_000001_add_registration_review_to_users';
    $path = database_path("migrations/{$migrationName}.php");
    \App\Support\OnlineMigrationPolicy::check([$migrationName => $path], base_path('ops/online-migrations.json'));
    $migration = require $path;
    $migration->down();
    $existing = makeUserWithRole('requester', ['title' => 'Инженер', 'account_status' => 'pending']);
    $migration->up();

    $legacy = makeUserWithRole('requester', ['account_status' => 'approved']);
    expect($existing->fresh()->title)->toBe('Инженер')
        ->and($existing->fresh()->account_status)->toBe('pending')
        ->and($existing->fresh()->registration_token)->toBeNull()
        ->and($legacy->fresh()->registration_rejection_reason)->toBeNull()
        ->and($legacy->fresh()->isApproved())->toBeTrue();
});

it('reviews the cash handover migration and preserves writes from the previous release', function () {
    seedRoles();
    $request = ApprovalRequest::create([
        'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id,
        'type' => 'approval', 'name' => 'Existing cash request', 'status' => 'approved',
        'transaction_type' => 'cash', 'currency' => 'UZS', 'total_price' => 100,
    ]);
    $migrationName = '2026_11_25_000001_add_cash_handover_to_request_tranches';
    $migrationPath = "database/migrations/{$migrationName}.php";
    $migration = require base_path($migrationPath);
    $migration->down();
    DB::table('migrations')->where('migration', $migrationName)->delete();

    $legacyTranche = ['approval_request_id' => $request->id, 'amount' => 40, 'status' => 'pending'];
    $existingId = DB::table('request_tranches')->insertGetId($legacyTranche);
    $this->artisan('deployment:migrate', ['--check' => true])
        ->expectsOutput('1 reviewed migrations pending.')->assertSuccessful();
    expect(Schema::hasColumn('request_tranches', 'cash_handover'))->toBeFalse();

    if (DB::connection()->getDriverName() === 'pgsql') {
        $relationFileQuery = "SELECT pg_relation_filenode('request_tranches'::regclass)";
        $relationFile = DB::scalar($relationFileQuery);
        $this->artisan('deployment:migrate')->assertSuccessful();
        expect(DB::scalar($relationFileQuery))->toBe($relationFile);
    } else {
        $this->artisan('migrate', ['--path' => $migrationPath, '--force' => true])->assertSuccessful();
    }

    $existing = DB::table('request_tranches')->find($existingId);
    expect((float) $existing->amount)->toBe(40.0)->and($existing->cash_handover)->toBeNull();

    $legacyId = DB::table('request_tranches')->insertGetId(array_replace($legacyTranche, ['amount' => 60]));
    DB::table('request_tranches')->where('id', $existingId)->update(['status' => 'paid', 'paid_at' => now()]);
    expect(DB::table('request_tranches')->find($legacyId)->cash_handover)->toBeNull()
        ->and(DB::table('request_tranches')->find($existingId)->status)->toBe('paid');
});
