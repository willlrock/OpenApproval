<?php

// Regression coverage for the web workflow audit of 29 October 2026.

use App\Models\ApprovalRequest;
use App\Models\Department;
use App\Models\Supplier;
use App\Services\ApprovalRequestCreation;
use App\Services\ApprovalWorkflow;
use App\Services\SupplyWorkflow;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->bot = fakeBot();
    $this->author = makeUserWithRole('requester');
    $this->director = makeUserWithRole('supplier');
    $this->approver = makeUserWithRole('approver');
    $this->admin = makeUserWithRole('superadmin');
    $this->project = makeProject('Web logic audit');
    foreach ([$this->author, $this->director, $this->approver] as $user) {
        $user->projects()->attach($this->project);
    }
});

function fixedWebRequest(array $overrides = []): ApprovalRequest
{
    return ApprovalRequest::create(array_replace([
        'project_id' => test()->project->id,
        'applicant_id' => test()->author->id,
        'type' => 'approval', 'status' => 'approved', 'name' => 'Audit request',
        'total_price' => 100, 'currency' => 'UZS', 'transaction_type' => 'bank',
        'expected_approval_level' => 1, 'revision' => 1,
    ], $overrides));
}

test('card supplies a usable state token for all three financial operations', function (string $operation) {
    $request = fixedWebRequest();
    $tranche = $request->tranches()->create(['amount' => 100, 'status' => 'pending']);
    $page = $this->actingAs($this->admin)->get(route('requests.detail', $request))->assertOk();
    $data = $page->viewData('page')['props']['request']['tranches'][0];
    expect($data['can_manage'])->toBeTrue()->and($data['state_token'])->toBe($tranche->stateToken());
    $this->putJson(route('finance.tranches.update', [$request, $tranche]), [
        'operation' => $operation, 'state_token' => $data['state_token'],
        'promised_date' => today()->addDay()->toDateString(), 'reschedule_reason' => 'Audit',
        'failure_reason' => 'Audit',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($tranche->fresh()->status)->toBe(match ($operation) {
        'payment' => 'paid', 'rejection' => 'failed', default => 'pending'
    });
    if ($operation === 'promise') {
        expect($tranche->fresh()->promised_date->toDateString())->toBe(today()->addDay()->toDateString());
    }
})->with(['payment', 'promise', 'rejection']);

test('supply filters return only the selected state', function (string $status) {
    fixedWebRequest(['type' => 'supply', 'status' => 'pending_supply']);
    fixedWebRequest(['applicant_id' => $this->director->id, 'supply_applicant_id' => $this->author->id, 'status' => $status]);
    $this->actingAs($this->director)->get(route('supply.requests', ['status' => $status]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.status', $status)->where('requests.total', 1)->where('requests.data.0.status', $status));
})->with(['pending_approval', 'approval_paused', 'paid', 'approved', 'rejected', 'cancelled']);

test('original author retains converted supply in both personal lists and submission links', function () {
    $request = fixedWebRequest(['type' => 'supply', 'status' => 'pending_supply']);
    $item = $request->items()->create(['name' => 'Cable', 'quantity' => 1]);
    app(SupplyWorkflow::class)->convert($request->id, $this->director, [
        'revision' => 1, 'currency' => 'UZS', 'supplier_name' => 'Audit vendor', 'transaction_type' => 'bank',
        'approvers' => [$this->approver->id], 'items' => [['id' => $item->id, 'quantity' => 1, 'price_per_unit' => 100]],
    ]);
    $this->actingAs($this->author)->get(route('requests.detail', $request))->assertOk();
    $this->get(route('my-requests'))->assertInertia(fn ($page) => $page->where('requests.total', 1)->where('requests.data.0.id', $request->id));
    $this->get(route('request-drafts.index'))->assertInertia(fn ($page) => $page->where('submitted.total', 1));
    $this->get(route('request-submissions.show', $request))->assertRedirect(route('requests.detail', ['id' => $request->id, 'back' => '/request-drafts']));
});

test('personal and administrative decision journals retain previous version decisions', function () {
    $request = fixedWebRequest(['status' => 'pending_approval']);
    $request->items()->create(['name' => 'Cable', 'quantity' => 1, 'price_per_unit' => 100, 'total_price' => 100]);
    $request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'pending']);
    app(ApprovalWorkflow::class)->reject($request->id, $this->approver, 'Correct the price', 1, true);
    $this->actingAs($this->approver)->get(route('my-approvals', ['tab' => 'history']))
        ->assertInertia(fn ($page) => $page->where('history.total', 1));
    app(ApprovalRequestCreation::class)->create($this->author, [
        'type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'UZS', 'transaction_type' => 'bank',
        'supplier_name' => 'Audit vendor', 'items' => [['name' => 'Cable', 'quantity' => 1, 'price_per_unit' => 120]],
        'approvers' => [$this->approver->id],
    ], editId: $request->id, expectedRevision: 1);
    expect(DB::table('request_revisions')->where('approval_request_id', $request->id)->count())->toBe(1);
    $this->get(route('my-approvals', ['tab' => 'history']))->assertInertia(fn ($page) => $page->where('history.total', 1)->where('history.data.0.version', 1)->where('history.data.0.approval_comment', 'На доработку: Correct the price'));
    $this->get(route('my-approvals', ['tab' => 'history', 'history_page' => 2]))
        ->assertInertia(fn ($page) => $page->where('history.total', 1)->where('history.current_page', 2)->has('history.data', 0));
    $this->actingAs($this->admin)->get(route('logs'))->assertInertia(fn ($page) => $page->where('logs.total', 1)->where('logs.data.0.version', 1));
    $this->get(route('logs', ['status' => 'approved']))
        ->assertInertia(fn ($page) => $page->where('logs.total', 0)->has('logs.data', 0));
});

test('decision journal deduplicates before applying a status filter', function () {
    $request = fixedWebRequest();
    $decision = $request->approvals()->create([
        'approver_id' => $this->approver->id, 'level' => 1, 'status' => 'rejected',
        'action_date' => now()->subDay(), 'comment' => 'Original decision',
    ]);
    app(\App\Services\RequestHistory::class)->archive($request);
    $request->update(['revision' => 2]);
    $decision->update(['status' => 'approved', 'action_date' => now(), 'comment' => 'Later copy']);

    $this->actingAs($this->admin)->get(route('logs', ['status' => 'approved']))
        ->assertInertia(fn ($page) => $page->where('logs.total', 0));
    $this->get(route('logs', ['status' => 'rejected']))
        ->assertInertia(fn ($page) => $page->where('logs.total', 1)->where('logs.data.0.version', 1)
            ->where('logs.data.0.comment', 'Original decision'));
});

test('supplier creation from request preserves its directory INN in the request', function () {
    $request = fixedWebRequest(['status' => 'rejected', 'supplier_name' => 'Audit vendor', 'supplier_inn' => null]);
    $this->actingAs($this->admin)->post(route('suppliers.attach', $request), [
        'create_from_name' => true, 'inn' => '001234567',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect(Supplier::sole()->inn)->toBe('001234567')
        ->and($request->fresh()->supplier_id)->toBe(Supplier::sole()->id)
        ->and($request->fresh()->supplier_inn)->toBe('001234567');
});

test('monthly chart includes February once at the end of March', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-03-31 12:00:00'));
    fixedWebRequest()->forceFill(['created_at' => \Carbon\Carbon::parse('2026-02-15 12:00:00')])->save();
    $page = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
    $charts = $page->viewData('page')['props']['charts'];
    expect(array_column($charts['months'], 'key'))->toBe(['2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03'])
        ->and(count(array_unique(array_column($charts['months'], 'label'))))->toBe(6);
});

test('invalid sort direction returns a validation error', function () {
    $this->actingAs($this->admin)->getJson(route('requests', ['direction' => 'sideways']))->assertUnprocessable()->assertJsonValidationErrors('direction');
});

test('stale registration approval cannot overwrite the first decision or send another notification', function () {
    $department = Department::create(['name' => 'Audit department', 'project_id' => $this->project->id]);
    $this->author->update(['account_status' => 'pending', 'password' => 'AuditPassword123']);
    $url = route('registrations.approve', $this->author);
    $input = ['role_id' => $this->approver->role_id, 'title' => 'First decision', 'project_ids' => [$this->project->id], 'department_ids' => [$department->id]];
    $this->actingAs($this->admin)->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
    $sent = count($this->bot->messages);
    $input['role_id'] = $this->director->role_id;
    $input['title'] = 'Stale second decision';
    $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('error');
    expect($this->author->fresh()->role)->toBe('approver')->and($this->author->fresh()->title)->toBe('First decision')
        ->and(count($this->bot->messages))->toBe($sent);
});

test('registration phone search finds an existing pending account', function () {
    $this->author->update(['account_status' => 'pending', 'phone' => '998901234567']);
    $this->actingAs($this->admin)->get(route('registrations', ['search' => '998901234567']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('users.total', 1)->where('counts.pendingCount', 1));
});

test('stale pending approval cannot undo a rejection but explicit reconsideration is allowed', function () {
    $department = Department::create(['name' => 'Operations', 'project_id' => $this->project->id]);
    $this->author->update(['account_status' => 'pending']);
    $this->actingAs($this->admin)->post(route('registrations.reject', $this->author), ['reason' => 'title'])->assertRedirect();
    $input = ['expected_status' => 'pending', 'role_id' => $this->approver->role_id, 'project_ids' => [$this->project->id], 'department_ids' => [$department->id]];
    $this->postJson(route('registrations.approve', $this->author), $input)->assertUnprocessable()->assertJsonValidationErrors('error');
    expect($this->author->fresh()->account_status)->toBe('rejected');
    $input['expected_status'] = 'rejected';
    $input['registration_token'] = $this->author->fresh()->registration_token;
    $this->postJson(route('registrations.approve', $this->author), $input)->assertRedirect()->assertSessionHasNoErrors();
    expect($this->author->fresh()->account_status)->toBe('approved');
});

test('actual delivery can be recorded after approval and payment without changing financial data', function () {
    $request = fixedWebRequest(['type' => 'supply', 'status' => 'pending_supply']);
    $item = $request->items()->create(['name' => 'Cable', 'quantity' => 1]);
    $input = [
        'revision' => 1, 'currency' => 'UZS', 'supplier_name' => 'Audit vendor', 'transaction_type' => 'bank',
        'deadline_from_supplier' => today()->addDay()->toDateString(),
        'approvers' => [$this->approver->id], 'items' => [['id' => $item->id, 'quantity' => 1, 'price_per_unit' => 100]],
    ];
    $converted = app(SupplyWorkflow::class)->convert($request->id, $this->director, $input);
    app(ApprovalWorkflow::class)->approve($converted->id, $this->approver, null, $converted->revision);
    app(\App\Services\TrancheWorkflow::class)->update($this->admin, $converted->id, $converted->tranches()->sole()->id, ['status' => 'paid']);
    $this->travel(2)->days();
    $input['revision'] = $converted->revision;
    $input['factual_delivery_date'] = today()->toDateString();
    $this->actingAs($this->director)->postJson(route('supply.requests.delivery', $converted), $input)->assertRedirect()->assertSessionHasNoErrors();
    expect($converted->fresh()->factual_delivery_date->toDateString())->toBe(today()->toDateString())
        ->and($converted->fresh()->status)->toBe('paid')
        ->and($converted->fresh()->revision)->toBe(2)
        ->and(ApprovalRequest::overdueSupply()->whereKey($converted->id)->exists())->toBeFalse();
    $this->postJson(route('supply.requests.delivery', $converted), $input)->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('request_effects')->where('event', 'delivered')->count())->toBe(1);
    $this->get(route('requests.detail', $converted))->assertInertia(fn ($page) => $page
        ->where('request.can_record_delivery', false)->where('request.delivery_recorded_by', $this->director->full_name)
        ->where('request.factual_delivery_date', today()->toDateString()));
});

test('delivery notifications include the recorded date in the recipient language and send only once', function (string $lang, string $heading, string $dateLabel) {
    $this->author->update(['lang' => $lang]);
    $request = fixedWebRequest(['applicant_id' => $this->director->id, 'supply_applicant_id' => $this->author->id]);
    $date = today()->subDays(2);
    $this->actingAs($this->director)->postJson(route('supply.requests.delivery', $request), [
        'revision' => $request->revision, 'factual_delivery_date' => $date->toDateString(),
    ])->assertRedirect()->assertSessionHasNoErrors();
    $effect = DB::table('request_effects')->where('approval_request_id', $request->id)->where('event', 'delivered')->sole();
    expect($this->bot->messagesTo($this->author->telegram_id))->toBeEmpty();

    app(\App\Services\RequestEffects::class)->deliver($effect->id);

    $messages = $this->bot->messagesTo($this->author->telegram_id);
    expect($messages)->toHaveCount(1)
        ->and(strip_tags($messages[0]['text']))->toContain($heading.' #'.$request->id, $request->name, $this->project->name, $dateLabel.': '.$date->format('d.m.Y'))
        ->and($messages[0]['text'])->not->toContain('notifications.')
        ->and(DB::table('request_effects')->where('id', $effect->id)->value('completed_at'))->not->toBeNull();
    app(\App\Services\RequestEffects::class)->deliver($effect->id);
    expect($this->bot->messagesTo($this->author->telegram_id))->toHaveCount(1)
        ->and($request->fresh()->status)->toBe('approved');
})->with([
    'Russian' => ['ru', '📦 Поставка зафиксирована', 'Фактическая дата поставки'],
    'English' => ['en', '📦 Delivery recorded', 'Actual delivery date'],
]);

test('delivery receipt remains attributable after operational retention', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    $request = fixedWebRequest(['supply_applicant_id' => $this->author->id]);
    $this->actingAs($this->director)->postJson(route('supply.requests.delivery', $request), [
        'revision' => 1, 'factual_delivery_date' => today()->toDateString(),
    ])->assertRedirect();
    DB::table('request_effects')->where('event', 'delivered')->update(['completed_at' => now()->subYears(2), 'completed_steps' => '["message:1"]']);
    app(\App\Services\OperationalDataRetention::class)->run(true);
    $receipt = json_decode(DB::table('request_effects')->where('event', 'delivered')->value('payload'), true);
    expect($receipt['recorded_by'])->toBe($this->director->id)->and($receipt['factual_delivery_date'])->toBe(today()->toDateString());
});

test('delivery enforces current role project and workflow boundaries', function (string $role, bool $assigned, bool $active, string $status, bool $converted, int $expected) {
    $actor = makeUserWithRole($role);
    if ($assigned) {
        $actor->projects()->attach($this->project);
    }
    $this->project->update(['is_active' => $active]);
    $request = fixedWebRequest(['status' => $status, 'supply_applicant_id' => $converted ? $this->author->id : null]);
    $this->actingAs($actor)->postJson(route('supply.requests.delivery', $request), [
        'revision' => 1, 'factual_delivery_date' => today()->toDateString(),
    ])->assertStatus($expected);
    expect($request->fresh()->factual_delivery_date !== null)->toBe($expected === 302);
})->with([
    ['supplier', true, true, 'approved', true, 302],
    ['supplier', true, true, 'paid', true, 302],
    ['superadmin', false, true, 'paid', true, 302],
    ['supplier', false, true, 'approved', true, 403],
    ['supplier', true, false, 'approved', true, 403],
    ['supplier', true, true, 'pending_approval', true, 403],
    ['supplier', true, true, 'rejected', true, 403],
    ['superadmin', true, true, 'approved', false, 404],
    ['requester', true, true, 'approved', true, 403],
    ['treasurer', true, true, 'approved', true, 403],
    ['admin', true, true, 'approved', true, 403],
]);

test('delivery rejects stale revisions future dates and changing an already recorded date', function () {
    $request = fixedWebRequest(['supply_applicant_id' => $this->author->id]);
    $tranche = $request->tranches()->create(['amount' => 100, 'status' => 'pending']);
    $token = $tranche->stateToken();
    $url = route('supply.requests.delivery', $request);
    $this->actingAs($this->director)->postJson($url, ['revision' => 9, 'factual_delivery_date' => today()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('revision');
    $this->postJson($url, ['revision' => 1, 'factual_delivery_date' => today()->addDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('factual_delivery_date');
    $this->postJson($url, ['revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('factual_delivery_date');
    $this->postJson($url, ['revision' => 1, 'factual_delivery_date' => today()->toDateString()])->assertRedirect()->assertSessionHasNoErrors();
    $this->postJson($url, ['revision' => 1, 'factual_delivery_date' => today()->subDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('factual_delivery_date');
    expect($tranche->fresh()->stateToken())->toBe($token)->and($request->fresh()->revision)->toBe(1)
        ->and($request->fresh()->status)->toBe('approved')->and(DB::table('request_effects')->where('event', 'delivered')->count())->toBe(1);
});

test('history deduplicates unchanged decisions across snapshots and mixes current decisions in date order', function () {
    $request = fixedWebRequest();
    $old = $request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()->subDay(), 'comment' => 'Original decision']);
    app(\App\Services\RequestHistory::class)->archive($request);
    $request->update(['revision' => 2]);
    app(\App\Services\RequestHistory::class)->archive($request);
    $request->update(['revision' => 3]);
    $newer = fixedWebRequest();
    $recent = $newer->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'rejected', 'action_date' => now(), 'comment' => 'Latest decision']);
    $other = makeUserWithRole('approver');
    $newer->approvals()->create(['approver_id' => $other->id, 'level' => 2, 'status' => 'approved', 'action_date' => now()]);
    $this->actingAs($this->approver)->get(route('my-approvals', ['tab' => 'history']))->assertInertia(fn ($page) => $page
        ->where('history.total', 2)->where('history.data.0.decision_id', $recent->id)
        ->where('history.data.1.decision_id', $old->id)->where('history.data.1.version', 1));
    $this->actingAs($this->admin)->get(route('logs'))->assertInertia(fn ($page) => $page->where('logs.total', 3));
});

test('archived history respects local date boundaries text and ID search and stable pagination', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-10-29 00:15:00', config('app.timezone')));
    for ($i = 0; $i < 17; $i++) {
        $request = fixedWebRequest(['name' => 'Архивная заявка '.$i]);
        $request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'approved', 'action_date' => now(), 'comment' => 'Archive '.$i]);
        app(\App\Services\RequestHistory::class)->archive($request);
        $request->approvals()->delete();
        $request->update(['revision' => 2, 'name' => 'Renamed current request']);
    }
    $this->actingAs($this->approver)->get(route('my-approvals', ['tab' => 'history', 'search' => 'архивная']))
        ->assertInertia(fn ($page) => $page->where('history.total', 17)->has('history.data', 15));
    $this->get(route('my-approvals', ['tab' => 'history', 'search' => 'архивная', 'history_page' => 2]))
        ->assertInertia(fn ($page) => $page->where('history.total', 17)->has('history.data', 2));
    $this->get(route('my-approvals', ['tab' => 'history', 'search' => '#'.$request->id]))
        ->assertInertia(fn ($page) => $page->where('history.total', 1)->where('history.data.0.name', 'Архивная заявка 16'));
    $this->actingAs($this->admin)->get(route('logs', ['status' => 'approved', 'date_from' => '2026-10-29', 'date_to' => '2026-10-29']))
        ->assertInertia(fn ($page) => $page->where('logs.total', 17)->where('logs.data.0.action_date', '29.10.2026 00:15'));
    $this->get(route('logs', ['date_to' => '2026-10-28']))->assertInertia(fn ($page) => $page->where('logs.total', 0));
});

test('registration phone search accepts formatting and legacy unnormalised rows without broadening name searches', function () {
    $this->author->update(['account_status' => 'pending', 'phone' => '+998 (90) 123-45-67']);
    DB::table('users')->where('id', $this->author->id)->update(['phone_normalized' => null]);
    foreach (['998901234567', '+998 (90) 123-45-67', '123-45-67'] as $term) {
        $this->actingAs($this->admin)->get(route('registrations', ['search' => $term]))
            ->assertInertia(fn ($page) => $page->where('users.total', 1));
    }
    $this->get(route('registrations', ['search' => 'No account 123']))->assertInertia(fn ($page) => $page->where('users.total', 0));
});

test('request query validation rejects invalid filters instead of database errors', function (array $filters, string $key) {
    $this->actingAs($this->admin)->getJson(route('requests', $filters))->assertUnprocessable()->assertJsonValidationErrors($key);
})->with([
    [['direction' => ['asc']], 'direction'], [['sort' => 'unknown'], 'sort'],
    [['project_id' => 'unknown'], 'project_id'], [['date_from' => '2026-02-30'], 'date_from'],
    [['date_from' => '2026-10-29', 'date_to' => '2026-10-28'], 'date_to'],
    [['status' => 'unknown'], 'status'], [['type' => 'unknown'], 'type'],
]);

test('supplier attachment never silently ignores a conflicting directory INN', function () {
    $supplier = Supplier::create(['name' => 'Audit vendor', 'inn' => '111']);
    $request = fixedWebRequest(['status' => 'rejected', 'supplier_name' => $supplier->name]);
    $this->actingAs($this->admin)->postJson(route('suppliers.attach', $request), ['create_from_name' => true, 'inn' => '222'])
        ->assertUnprocessable()->assertJsonValidationErrors('inn');
    expect($supplier->fresh()->inn)->toBe('111')->and($request->fresh()->supplier_id)->toBeNull();
});

test('a populated department cannot be transferred into another project implicitly', function () {
    $department = Department::create(['name' => 'Operations', 'project_id' => $this->project->id]);
    $this->author->departments()->attach($department);
    $other = makeProject('Other project');
    $this->actingAs($this->admin)->putJson(route('departments.update', $department), ['name' => 'Operations', 'project_id' => $other->id])
        ->assertUnprocessable()->assertJsonValidationErrors('project_id');
    expect($department->fresh()->project_id)->toBe($this->project->id)
        ->and($this->author->projects()->whereKey($other->id)->exists())->toBeFalse();
});
