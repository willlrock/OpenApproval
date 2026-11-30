<?php

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\AccountActivation;
use App\Services\AuthorRequestCancellation;
use App\Services\RequestEffects;
use App\Services\UserAdministration;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    seedRoles();
    $this->admin = makeUserWithRole('superadmin');
    $this->author = makeUserWithRole('requester');
    $this->project = makeProject('Cancellation workflow');
});

function requestForCancellation(User $author, string $status): ApprovalRequest
{
    return ApprovalRequest::create([
        'name' => 'Cancellation workflow fixture', 'type' => 'approval', 'status' => $status,
        'applicant_id' => $author->id, 'project_id' => test()->project->id, 'revision' => 1,
    ]);
}

test('only open requests submitted by the user are cancelled on a real role or activation change', function (string $change) {
    $open = collect(['pending_approval', 'approval_paused', 'revision_requested', 'pending_supply'])
        ->map(fn ($status) => requestForCancellation($this->author, $status));
    $other = requestForCancellation(makeUserWithRole('requester'), 'pending_approval');
    $protected = collect(['approved', 'paid', 'rejected', 'cancelled', 'draft'])
        ->mapWithKeys(fn ($status) => [$status => requestForCancellation($this->author, $status)]);
    $withPayment = requestForCancellation($this->author, 'pending_approval');
    $withPayment->tranches()->create(['amount' => 100, 'status' => 'paid']);
    $action = match ($change) {
        'role_changed' => fn () => app(UserAdministration::class)->update(
            $this->admin, $this->author->id, ['role_id' => Role::where('name', 'supplier')->value('id')]),
        'deactivated' => fn () => app(AccountActivation::class)->update($this->admin, $this->author->id, false),
        'deactivated_in_update' => fn () => app(UserAdministration::class)->update(
            $this->admin, $this->author->id, ['is_active' => false]),
    };

    $action();
    $action();

    foreach ($open as $request) {
        $fresh = $request->fresh();
        expect($fresh->status)->toBe('cancelled')->and($fresh->revision)->toBe(2)
            ->and($fresh->cancelled_by)->toBe($this->admin->id)
            ->and($fresh->cancellation_reason)->not->toBeEmpty();
        $audit = DB::table('request_audit_events')->where('approval_request_id', $request->id)->sole();
        $effect = DB::table('request_effects')->where('approval_request_id', $request->id)->sole();
        $cause = $change === 'deactivated_in_update' ? 'deactivated' : $change;
        expect($audit->event)->toBe('request_auto_cancelled')
            ->and(json_decode($audit->details, true)['previous_status'])->toBe($request->status)
            ->and($effect->event)->toBe('cancelled')
            ->and(json_decode($effect->payload, true)['author_access_cause'])->toBe($cause);
    }
    foreach ($protected as $status => $request) {
        expect($request->fresh()->status)->toBe($status)->and($request->fresh()->revision)->toBe(1);
    }
    expect($other->fresh()->status)->toBe('pending_approval')
        ->and($withPayment->fresh()->status)->toBe('pending_approval');
})->with(['role_changed', 'deactivated', 'deactivated_in_update']);

test('a title edit leaves the request open and cancellation notifies the current participants once', function () {
    $request = requestForCancellation($this->author, 'pending_approval');
    $approver = makeUserWithRole('approver');
    $approver->projects()->attach($this->project);
    $outsider = makeUserWithRole('approver');
    $request->approvals()->create(['approver_id' => $approver->id, 'level' => 1, 'status' => 'pending']);
    $request->approvals()->create(['approver_id' => $outsider->id, 'level' => 2, 'status' => 'pending']);

    app(UserAdministration::class)->update($this->admin, $this->author->id, ['title' => 'New job title']);
    expect($request->fresh()->status)->toBe('pending_approval');

    $bot = fakeBot();
    app(AccountActivation::class)->update($this->admin, $this->author->id, false);
    expect($bot->messagesTo($approver->telegram_id))->toBeEmpty();
    $effect = DB::table('request_effects')->where('event', 'cancelled')->sole();
    app(RequestEffects::class)->deliver($effect->id);
    app(RequestEffects::class)->deliver($effect->id);

    expect($bot->messagesTo($approver->telegram_id))->toHaveCount(1)
        ->and($bot->messagesTo($approver->telegram_id)[0]['text'])->toContain('Аккаунт автора деактивирован')
        ->and($bot->messagesTo($outsider->telegram_id))->toBeEmpty()
        ->and($bot->messagesTo($this->author->telegram_id))->toBeEmpty();
});

test('the backfill previews and cancels only eligible requests for the selected inactive author', function () {
    $this->author->update(['is_active' => false]);
    $other = makeUserWithRole('requester', ['is_active' => false]);
    $active = makeUserWithRole('supplier');
    $legacy = requestForCancellation($this->author, 'pending_approval');
    $transferred = requestForCancellation($active, 'revision_requested');
    $transferred->update(['supply_applicant_id' => $this->author->id]);
    $outsideScope = requestForCancellation($other, 'approval_paused');
    $withPayment = requestForCancellation($this->author, 'pending_supply');
    $withPayment->tranches()->create(['amount' => 100, 'status' => 'paid']);
    $approved = requestForCancellation($this->author, 'approved');
    $activeRequest = requestForCancellation($active, 'pending_approval');
    $activeRequest->approvals()->create(['approver_id' => $this->author->id, 'level' => 1, 'status' => 'pending']);
    $command = 'requests:cancel-inactive-authors';
    $authorFilter = ['--user' => $this->author->id];

    $this->artisan($command, $authorFilter)
        ->expectsOutputToContain("К отмене #{$legacy->id}")
        ->expectsOutputToContain("К отмене #{$transferred->id}")
        ->expectsOutputToContain('Предпросмотр. К отмене: 2.')
        ->assertSuccessful();
    expect($legacy->fresh()->status)->toBe('pending_approval');
    expect(DB::table('request_audit_events')->count())->toBe(0);
    expect(DB::table('request_revisions')->count())->toBe(0);
    expect(DB::table('request_effects')->count())->toBe(0);

    $options = $authorFilter + ['--apply' => true, '--actor' => $this->admin->id];
    $this->artisan($command, $options)->expectsOutputToContain('Отменено заявок: 2.')->assertSuccessful();
    $this->artisan($command, $options)->expectsOutputToContain('Отменено заявок: 0.')->assertSuccessful();

    foreach ([$legacy, $transferred] as $request) {
        expect($request->fresh()->status)->toBe('cancelled')
            ->and($request->fresh()->cancellation_reason)->toBe('Аккаунт автора деактивирован.')
            ->and($request->fresh()->cancelled_by)->toBe($this->admin->id)
            ->and($request->fresh()->revision)->toBe(2);
        $audit = DB::table('request_audit_events')->where('approval_request_id', $request->id)->sole();
        expect($audit->event)->toBe('request_auto_cancelled')
            ->and((int) $audit->actor_id)->toBe($this->admin->id)
            ->and(json_decode($audit->details, true))->toBe([
                'previous_status' => $request->status, 'author_id' => $this->author->id,
                'cause' => 'deactivated', 'source' => 'inactive_author_backfill',
            ]);
        expect(DB::table('request_revisions')->where('approval_request_id', $request->id)->count())->toBe(1);
    }
    foreach ([$outsideScope, $withPayment, $approved, $activeRequest] as $request) {
        expect($request->fresh()->status)->toBe($request->status);
    }
    expect(DB::table('request_effects')->count())->toBe(0);
});

test('the backfill queues one notification event for a request with two inactive authors when enabled', function () {
    $this->author->update(['is_active' => false]);
    $supplier = makeUserWithRole('supplier', ['is_active' => false]);
    $request = requestForCancellation($supplier, 'approval_paused');
    $request->update(['supply_applicant_id' => $this->author->id]);

    $this->artisan('requests:cancel-inactive-authors', ['--apply' => true, '--actor' => $this->admin->id, '--notify' => true])
        ->expectsOutputToContain('Отменено заявок: 1.')
        ->assertSuccessful();

    $effect = DB::table('request_effects')->where('approval_request_id', $request->id)->sole();
    expect($effect->event)->toBe('cancelled')
        ->and(json_decode($effect->payload, true)['author_access_cause'])->toBe('deactivated');
});

test('backfill rejects an invalid scope or actor before cancelling anything', function () {
    $this->author->update(['is_active' => false]);
    $request = requestForCancellation($this->author, 'pending_supply');
    $command = 'requests:cancel-inactive-authors';
    $apply = ['--apply' => true, '--actor' => $this->admin->id];

    $this->artisan($command, $apply + ['--user' => null])->assertExitCode(2);
    $this->artisan($command, $apply + ['--user' => $this->admin->id])->assertExitCode(2);
    $this->artisan($command, ['--apply' => true])->assertExitCode(2);
    $this->artisan($command, ['--apply' => true, '--actor' => makeUserWithRole('admin')->id])->assertExitCode(2);
    $this->artisan($command, ['--notify' => true])->assertExitCode(2);

    expect($request->fresh()->status)->toBe('pending_supply');
});

test('backfill rechecks operator access, author reactivation and recent payments before cancellation', function () {
    $this->author->update(['is_active' => false]);
    $request = requestForCancellation($this->author, 'pending_approval');
    $cancellation = app(AuthorRequestCancellation::class);
    expect($cancellation->inactiveAuthorRequests($this->author->id)->exists())->toBeTrue();

    $this->admin->fresh()->update(['is_active' => false]);
    expect(fn () => $cancellation->cancelForInactiveAuthor($request->id, $this->author->id, $this->admin, false))
        ->toThrow(HttpException::class);
    $this->admin->fresh()->update(['is_active' => true]);

    $this->author->update(['is_active' => true]);
    expect($cancellation->cancelForInactiveAuthor($request->id, $this->author->id, $this->admin, false))->toBeFalse();

    $this->author->update(['is_active' => false]);
    $request->tranches()->create(['amount' => 100, 'status' => 'paid']);
    expect($cancellation->cancelForInactiveAuthor($request->id, $this->author->id, $this->admin, false))->toBeFalse();
    expect($request->fresh()->status)->toBe('pending_approval');
    expect(DB::table('request_audit_events')->count())->toBe(0);
});

test('backfill skips requests whose author is reactivated while loading a batch', function () {
    $this->author->update(['is_active' => false]);
    $request = requestForCancellation($this->author, 'pending_approval');
    DB::listen(function (QueryExecuted $query) {
        if (str_contains($query->sql, 'from "approval_requests"') && str_contains($query->sql, '"users"."is_active"')) {
            $this->author->update(['is_active' => true]);
        }
    });

    $this->artisan('requests:cancel-inactive-authors', ['--apply' => true, '--actor' => $this->admin->id])
        ->expectsOutputToContain('Отменено заявок: 0.')
        ->assertSuccessful();

    expect($this->author->fresh()->is_active)->toBeTrue()
        ->and($request->fresh()->status)->toBe('pending_approval');
});
