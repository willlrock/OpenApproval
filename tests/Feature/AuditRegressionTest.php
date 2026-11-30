<?php

use App\Exports\RequestItemsExport;
use App\Models\ApprovalRequest;
use App\Services\AccountActivation;
use App\Services\ApprovalParticipantPolicy;
use App\Services\ApprovalRequestCreation;
use App\Services\ApprovalRouteRecovery;
use App\Services\RequestCreationNotifier;
use App\Services\RequestDeletion;
use App\Services\SupplyWorkflow;
use App\Services\UserAdministration;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    seedRoles();
    fakeBot();
    $this->withoutVite();
    Storage::fake('local');
    $this->admin = makeUserWithRole('superadmin');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->project = makeProject('Audit project');
    $this->owner->projects()->attach($this->project);
    $this->signer->projects()->attach($this->project);
    $this->r = ApprovalRequest::create(['name' => 'Independent expense', 'type' => 'approval',
        'status' => 'pending_approval', 'project_id' => $this->project->id,
        'applicant_id' => $this->owner->id, 'total_price' => 100, 'currency' => 'USD', 'expected_approval_level' => 1]);
    $this->r->items()->create(['name' => 'Real expense', 'quantity' => 1, 'price_per_unit' => 100, 'total_price' => 100]);
    $this->r->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
});

test('each spreadsheet starts item numbering at one in a long running worker', function () {
    foreach (range(1, 2) as $attempt) {
        $bytes = Excel::raw(new RequestItemsExport($this->r->fresh()->load('items')), \Maatwebsite\Excel\Excel::XLSX);
        $path = tempnam(sys_get_temp_dir(), 'teg-export-sequence-');
        file_put_contents($path, $bytes);
        try {
            expect(IOFactory::load($path)->getActiveSheet()->getCell('A2')->getValue())->toBe(1);
        } finally {
            unlink($path);
        }
    }
});

test('creation accepts the exact decimal half-cent total and persists it', function () {
    $created = app(ApprovalRequestCreation::class)->create($this->owner, [
        'type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'USD',
        'transaction_type' => 'bank', 'supplier_name' => 'Decimal vendor',
        'items' => [['name' => 'Fractional item', 'quantity' => 0.7, 'price_per_unit' => 0.05]],
        'approvers' => [$this->signer->id],
        'tranches' => [['amount' => 0.04, 'due_date' => today()->toDateString()]],
    ]);
    expect((float) $created->total_price)->toBe(0.04)
        ->and((float) $created->items()->first()->total_price)->toBe(0.04);
});

function manualAuditOptions(object $test): array
{
    return ['--applicant' => (string) $test->owner->id, '--project' => (string) $test->project->id,
        '--supplier' => 'Manual audit supplier', '--currency' => 'USD', '--tx' => 'bank',
        '--deadline' => today()->addDays(5)->format('d.m.Y'), '--item' => ['Fractional item||0.05|0.7'],
        '--approver' => [(string) $test->signer->id]];
}

test('cancelling manual creation leaves no supplier behind', function () {
    $this->artisan('request:create-manual', manualAuditOptions($this))
        ->expectsConfirmation('Создать заявку?', 'no')->assertSuccessful();
    expect(\App\Models\Supplier::where('name', 'Manual audit supplier')->exists())->toBeFalse();
});

test('manual creation rejects an inactive signer and rolls back the supplier', function () {
    $this->signer->update(['is_active' => false]);
    $this->artisan('request:create-manual', manualAuditOptions($this) + ['--force' => true])->assertFailed();
    expect(ApprovalRequest::count())->toBe(1)
        ->and(\App\Models\Supplier::where('name', 'Manual audit supplier')->exists())->toBeFalse();
});

test('manual creation uses workflow totals and the requested payment deadline without unsolicited notification', function () {
    $this->artisan('request:create-manual', manualAuditOptions($this) + ['--force' => true])->assertSuccessful();
    $created = ApprovalRequest::latest('id')->first();
    expect((float) $created->total_price)->toBe(0.04)
        ->and($created->tranches()->first()->due_date->toDateString())->toBe(today()->addDays(5)->toDateString())
        ->and(DB::table('request_creation_notifications')->where('approval_request_id', $created->id)->exists())->toBeFalse();
});

test('manual creation with notify retains a retryable outbox after a delivery failure', function () {
    $bot = Mockery::mock(\SergiX44\Nutgram\Nutgram::class);
    $bot->shouldReceive('sendMessage')->andThrow(new RuntimeException('Temporary delivery failure'));
    app()->instance(\SergiX44\Nutgram\Nutgram::class, $bot);
    $this->artisan('request:create-manual', manualAuditOptions($this) + ['--force' => true, '--notify' => true])->assertSuccessful();
    $created = ApprovalRequest::latest('id')->first();
    $notice = DB::table('request_creation_notifications')->where('approval_request_id', $created->id)->first();
    expect($notice)->not->toBeNull()->and($notice->delivered_at)->toBeNull();
});

test('restored request with inactive signer permits explicit route recovery', function () {
    app(RequestDeletion::class)->delete($this->r->id, $this->owner);
    app(AccountActivation::class)->update($this->admin, $this->signer->id, false);
    $this->actingAs($this->admin)->post(route('requests.restore', $this->r->id))->assertRedirect();
    $restored = $this->r->fresh();
    expect($restored->status)->toBe('approval_paused')
        ->and(app(ApprovalParticipantPolicy::class)->canDecide($restored, $this->signer))->toBeFalse()
        ->and(app(ApprovalRouteRecovery::class)->canRecover($restored, $this->admin))->toBeTrue();
});

test('doctor preserves independent expenses from different projects', function () {
    $other = makeProject('Completely separate project');
    $r = ApprovalRequest::create(['name' => $this->r->name, 'type' => 'approval', 'status' => 'pending_approval',
        'project_id' => $other->id, 'applicant_id' => $this->owner->id, 'total_price' => 100, 'currency' => 'EUR', 'expected_approval_level' => 1]);
    $r->items()->create(['name' => 'Different purchase', 'quantity' => 2, 'price_per_unit' => 50, 'total_price' => 100]);
    $r->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
    $this->artisan('requests:doctor', ['--fix' => true])->assertExitCode(0);
    expect($this->r->fresh()->status)->toBe('pending_approval')->and($r->fresh()->status)->toBe('pending_approval');
});

test('export preserves formula-like item names as literal text', function () {
    $this->r->items()->first()->update(['name' => '=1+1']);
    $bytes = Excel::raw(new RequestItemsExport($this->r->fresh()->load('items')), \Maatwebsite\Excel\Excel::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'teg-audit-xlsx-');
    file_put_contents($path, $bytes);
    try {
        $sheet = IOFactory::load($path)->getActiveSheet();
        expect($sheet->getCell('B2')->getDataType())->toBe('s')
            ->and($sheet->getCell('B2')->getCalculatedValue())->toBe('=1+1');
    } finally {
        unlink($path);
    }
});

test('failed signature writes preserve the previous signature and report validation errors', function () {
    $this->signer->update(['signature_path' => 'signatures/existing.png']);
    $image = UploadedFile::fake()->image('new.png');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturn(false);
    $disk->shouldReceive('delete')->zeroOrMoreTimes()->andReturn(true);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    $this->actingAs($this->admin)->post(route('users.signature.upload', $this->signer), ['signature' => $image, 'signature_reason' => 'Replace old signature'])
        ->assertRedirect()->assertSessionHasErrors('signature');
    expect($this->signer->fresh()->signature_path)->toBe('signatures/existing.png');
});

test('project membership revoked after validation is rechecked under workflow lock', function () {
    $owner = $this->owner;
    $admin = $this->admin;
    $revoked = false;
    $policy = Mockery::mock(ApprovalParticipantPolicy::class)->makePartial();
    $policy->shouldReceive('lockWorkflow')->andReturnUsing(function () use ($owner, $admin, &$revoked) {
        app(UserAdministration::class)->lockAdministrators();
        if (! $revoked) {
            $revoked = true;
            app(UserAdministration::class)->update($admin, $owner->id, [], []);
        }
    });
    app()->instance(ApprovalParticipantPolicy::class, $policy);
    expect(fn () => app(ApprovalRequestCreation::class)->create($owner, ['type' => 'approval', 'project_id' => $this->project->id,
        'currency' => 'USD', 'transaction_type' => 'bank', 'supplier_name' => 'Vendor',
        'items' => [['name' => 'Created after revocation', 'quantity' => 1, 'price_per_unit' => 10]], 'approvers' => [$this->signer->id]]))->toThrow(ValidationException::class);
    expect(ApprovalRequest::count())->toBe(1);
});

test('supply conversion requires the sum of rounded line amounts', function () {
    $supplier = makeUserWithRole('supplier');
    $supplier->projects()->attach($this->project);
    $this->r->update(['type' => 'supply', 'status' => 'pending_supply']);
    $first = $this->r->items()->first();
    $first->update(['quantity' => 1.5, 'price_per_unit' => null, 'total_price' => null]);
    $second = $this->r->items()->create(['name' => 'Second', 'quantity' => 1.5]);
    $data = ['revision' => 1, 'currency' => 'USD', 'transaction_type' => 'bank', 'supplier_name' => 'Vendor',
        'approvers' => [$this->signer->id], 'items' => [
            ['id' => $first->id, 'quantity' => 1.5, 'price_per_unit' => 0.01],
            ['id' => $second->id, 'quantity' => 1.5, 'price_per_unit' => 0.01]],
        'tranches' => [['amount' => 0.03, 'due_date' => today()->toDateString()]]];
    try {
        app(SupplyWorkflow::class)->convert($this->r->id, $supplier, $data);
        $this->fail('Expected UI total to be rejected');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('tranches');
    }
    $data['tranches'][0]['amount'] = 0.04;
    $converted = app(SupplyWorkflow::class)->convert($this->r->id, $supplier, $data);
    expect((float) $converted->total_price)->toBe(0.04);
});

test('restoration reschedules a discarded creation notification', function () {
    app(RequestCreationNotifier::class)->schedule($this->r);
    app(RequestDeletion::class)->delete($this->r->id, $this->owner);
    app(RequestCreationNotifier::class)->deliver($this->r->id);
    expect(DB::table('request_creation_notifications')->where('approval_request_id', $this->r->id)->value('delivered_at'))->not->toBeNull();
    $this->actingAs($this->admin)->post(route('requests.restore', $this->r->id))->assertRedirect();
    expect($this->r->fresh()->status)->toBe('pending_approval')
        ->and(DB::table('request_creation_notifications')->where('approval_request_id', $this->r->id)->value('delivered_at'))->toBeNull()
        ->and($this->r->approvals()->first()->notified_at)->toBeNull();
});

test('restoration notifies the current level and preserves previous decisions', function () {
    $next = makeUserWithRole('approver');
    $next->projects()->attach($this->project);
    $this->r->approvals()->update(['status' => 'approved']);
    $this->r->approvals()->create(['level' => 2, 'approver_id' => $next->id, 'status' => 'pending']);
    $this->r->update(['expected_approval_level' => 2]);
    app(RequestDeletion::class)->delete($this->r->id, $this->owner);
    app(RequestDeletion::class)->restore($this->r->id, $this->admin);
    $spy = fakeBot();
    app(RequestCreationNotifier::class)->deliver($this->r->id);
    expect($spy->messagesTo($next->telegram_id))->not->toBeEmpty()
        ->and($spy->messagesTo($this->signer->telegram_id))->toBeEmpty()
        ->and($this->r->fresh()->revision)->toBe(2)
        ->and($this->r->approvals()->where('level', 1)->value('status'))->toBe('approved');
});

test('signature upload succeeds with a real stored file', function () {
    $this->actingAs($this->admin)->post(route('users.signature.upload', $this->signer), [
        'signature' => UploadedFile::fake()->image('signature.png'),
    ])->assertRedirect()->assertSessionHasNoErrors();
    Storage::disk('local')->assertExists($this->signer->fresh()->signature_path);
});

test('tranche export keeps hostile and numeric-looking text literal and money numeric', function () {
    $this->r->update(['status' => 'approved', 'supplier_name' => '=HYPERLINK("https://example.invalid","vendor")']);
    $this->project->update(['name' => '00123']);
    $this->r->tranches()->create(['amount' => 100, 'comment' => '=1+1', 'status' => 'pending']);
    $bytes = Excel::raw(new App\Exports\TranchesExport($this->admin), \Maatwebsite\Excel\Excel::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'teg-export-');
    file_put_contents($path, $bytes);
    try {
        $sheet = IOFactory::load($path)->getActiveSheet();
        expect($sheet->getCell('B2')->getValue())->toBe('00123')
            ->and($sheet->getCell('D2')->getDataType())->toBe('s')
            ->and($sheet->getCell('H2')->getDataType())->toBe('s')
            ->and($sheet->getCell('E2')->getDataType())->toBe('n');
    } finally {
        unlink($path);
    }
});

test('financial export distinguishes rejected payments from pending payments', function () {
    $this->r->update(['status' => 'approved']);
    $tranche = $this->r->tranches()->create(['amount' => 100, 'status' => 'failed', 'failure_reason' => 'Declined']);
    $row = (new App\Exports\TranchesExport($this->admin))->map($tranche->load('approvalRequest.project', 'approvalRequest.applicant'));
    expect($row[8])->toBe('Отклонён');
});
