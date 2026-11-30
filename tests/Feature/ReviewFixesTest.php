<?php

use App\Models\ApprovalRequest;
use App\Models\RequestDraft;
use App\Models\Supplier;
use App\Services\ApprovalParticipantPolicy;
use App\Services\ApprovalRequestCreation;
use App\Services\SupplyWorkflow;
use App\Services\TrancheWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    seedRoles();
    fakeBot();
    $this->withoutVite();
    $this->author = makeUserWithRole('requester');
    $this->director = makeUserWithRole('supplier');
    $this->signer = makeUserWithRole('approver');
    $this->admin = makeUserWithRole('admin');
    $this->project = makeProject();
    foreach ([$this->author, $this->director, $this->signer] as $actor) {
        $actor->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create(['applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'approved', 'name' => 'Regression fixture', 'expected_approval_level' => 1,
        'total_price' => 100, 'currency' => 'UZS', 'transaction_type' => 'bank']);
    $this->tranche = $this->request->tranches()->create(['amount' => 100, 'status' => 'pending']);
});

test('server rounds decimal half cents exactly and refuses overflowing line totals', function () {
    expect(App\Support\RequestMoney::lineCents('3.5', '0.29'))->toBe(102)
        ->and(App\Support\RequestMoney::lineCents('0.001', '15.00'))->toBe(2)
        ->and(App\Support\RequestMoney::lineCents('1', '999999999.99'))->toBe(99999999999);
    expect(fn () => App\Support\RequestMoney::lineCents('100000000', '1000000000'))->toThrow(ValidationException::class);
});

test('legacy tranche payloads require the current state token', function () {
    $token = $this->tranche->stateToken();
    app(TrancheWorkflow::class)->update($this->admin, $this->request->id, $this->tranche->id, ['status' => 'failed', 'failure_reason' => 'Not permitted']);
    $url = route('finance.tranches.update', [$this->request, $this->tranche]);
    $this->actingAs($this->admin)->putJson($url, ['status' => 'paid'])->assertUnprocessable()->assertJsonValidationErrors('state_token');
    $this->putJson($url, ['status' => 'paid', 'state_token' => $token])->assertUnprocessable()->assertJsonValidationErrors('state_token');
    $this->putJson($url, [
        'state_token' => $this->tranche->fresh()->stateToken(),
        'status' => 'pending', 'failure_reason' => '', 'promised_date' => today()->addDay()->toDateString(), 'reschedule_reason' => 'New promise',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->tranche->fresh()->status)->toBe('failed')->and($this->tranche->fresh()->failure_reason)->toBe('Not permitted');
    $effect = DB::table('request_effects')->orderByDesc('id')->first();
    expect(json_decode($effect->payload, true)['reason'])->toBe('New promise');
});

test('a rejection and subsequent payment retain independent audit entries after outbox compaction', function () {
    $workflow = app(TrancheWorkflow::class);
    $workflow->rejectUnpaid($this->admin, $this->request->id, 'Waiting for bank confirmation');
    $workflow->update($this->admin, $this->request->id, $this->tranche->id, [
        'operation' => 'payment', 'state_token' => $this->tranche->fresh()->stateToken(), 'payment_proof' => 'Bank record',
    ]);
    DB::table('request_effects')->update(['completed_at' => now()->subYears(2)]);
    app(\App\Services\OperationalDataRetention::class)->run(true);

    $history = DB::table('request_audit_events')->where('approval_request_id', $this->request->id)->orderBy('id')->get();
    expect($history->pluck('event')->all())->toBe(['tranche_rejected', 'tranche_paid'])
        ->and($history->pluck('actor_id')->unique()->all())->toBe([$this->admin->id])
        ->and($history->pluck('tranche_id')->unique()->all())->toBe([$this->tranche->id])
        ->and(json_decode($history[0]->details, true)['reason'])->toBe('Waiting for bank confirmation')
        ->and(json_decode($history[1]->details, true)['previous_status'])->toBe('failed')
        ->and(json_decode($history[1]->details, true)['proof_attached'])->toBeTrue();
});

test('archive and restore create audit entries with the actor and the affected revision', function () {
    $request = $this->request;
    $request->update(['status' => 'rejected']);
    $workflow = app(\App\Services\RequestDeletion::class);
    $workflow->delete($request->id, $this->author);
    $workflow->restore($request->id, $this->admin);

    $history = DB::table('request_audit_events')->where('approval_request_id', $request->id)->orderBy('id')->get();
    expect($history->pluck('event')->all())->toBe(['request_deleted', 'request_restored'])
        ->and($history->pluck('actor_id')->all())->toBe([$this->author->id, $this->admin->id])
        ->and($history->pluck('revision')->all())->toBe([1, 2]);
});

test('stale operation snapshots cannot overwrite a payment rejection or a comment in the same second', function (string $operation) {
    $token = $this->tranche->stateToken();
    $data = $operation === 'rejection' ? ['status' => 'failed', 'failure_reason' => 'Not permitted'] : ['status' => 'pending', 'comment' => 'New comment'];
    app(TrancheWorkflow::class)->update($this->admin, $this->request->id, $this->tranche->id, $data);
    $this->actingAs($this->admin)->putJson(route('finance.tranches.update', [$this->request, $this->tranche]), [
        'operation' => 'promise', 'state_token' => $token, 'promised_date' => today()->addDay()->toDateString(), 'reschedule_reason' => 'Old tab',
    ])->assertUnprocessable()->assertJsonValidationErrors('state_token');
    expect($this->tranche->fresh()->promised_date)->toBeNull()->and(DB::table('tranche_deadline_changes')->count())->toBe(0);
})->with(['rejection', 'comment']);

test('operation snapshot permits a current promise and never accepts an unversioned new operation', function () {
    $url = route('finance.tranches.update', [$this->request, $this->tranche]);
    $this->actingAs($this->admin)->putJson($url, ['operation' => 'payment'])->assertUnprocessable()->assertJsonValidationErrors('state_token');
    $this->putJson($url, ['operation' => 'promise', 'state_token' => $this->tranche->stateToken(),
        'promised_date' => today()->addDay()->toDateString(), 'reschedule_reason' => 'New promise', 'status' => 'failed', 'failure_reason' => 'Must be ignored',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($this->tranche->fresh()->status)->toBe('pending')->and($this->tranche->fresh()->failure_reason)->toBeNull();
});

test('creation rechecks project membership after acquiring the workflow lock', function () {
    $policy = new class($this->author) extends ApprovalParticipantPolicy
    {
        private bool $armed = true;

        public function __construct(private App\Models\User $author) {}

        public function lockWorkflow(): void
        {
            if ($this->armed) {
                $this->armed = false;
                $this->author->projects()->detach();
            }
            parent::lockWorkflow();
        }
    };
    app()->instance(ApprovalParticipantPolicy::class, $policy);
    try {
        app(ApprovalRequestCreation::class)->create($this->author, ['type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'UZS',
            'transaction_type' => 'bank', 'supplier_name' => 'Vendor', 'approvers' => [$this->signer->id],
            'items' => [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 100]]]);
        test()->fail('Revoked project access must stop submission');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey('project_id');
    }
    expect(ApprovalRequest::count())->toBe(1)->and(DB::table('request_creation_notifications')->count())->toBe(0);
});

test('shared creation rejects excessive attachment metadata before writing a request', function (array $attachments, string $field) {
    try {
        app(ApprovalRequestCreation::class)->create($this->author, [], $attachments);
        test()->fail('Excessive attachments must be rejected');
    } catch (ValidationException $failure) {
        expect($failure->errors())->toHaveKey($field);
    }
    expect(ApprovalRequest::count())->toBe(1);
})->with([
    [array_fill(0, 21, ['file_type' => 'pdf']), 'attachments'],
    [[['file_type' => 'pdf', 'file_size' => 15 * 1024 * 1024 + 1]], 'attachments.0.file_size'],
]);

test('supply accepts the sum of individually rounded lines and rejects the unrounded schedule', function () {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $items = [];
    for ($i = 0; $i < 2; $i++) {
        $item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1.5]);
        $items[] = ['id' => $item->id, 'quantity' => 1.5, 'price_per_unit' => 0.01];
    }
    $data = ['revision' => 1, 'currency' => 'UZS', 'supplier_name' => 'Vendor', 'transaction_type' => 'bank', 'approvers' => [$this->signer->id],
        'items' => $items, 'tranches' => [['amount' => 0.03, 'due_date' => today()->toDateString()]]];
    expect(fn () => app(SupplyWorkflow::class)->convert($this->request->id, $this->director, $data))->toThrow(ValidationException::class);
    $this->tranche->delete();
    $data['tranches'][0]['amount'] = 0.04;
    $result = app(SupplyWorkflow::class)->convert($this->request->id, $this->director, $data);
    expect((float) $result->total_price)->toBe(0.04)->and((float) $result->items()->sum('total_price'))->toBe(0.04);
});

test('supply and directory share INN limits', function (int $length, int $status) {
    $this->actingAs($this->director)->postJson(route('supply.suppliers.store'), ['name' => 'Vendor', 'inn' => str_repeat('1', $length)])->assertStatus($status);
    if ($status === 200) {
        $supplier = Supplier::sole();
        $this->actingAs($this->admin)->putJson(route('suppliers.update', $supplier), ['name' => $supplier->name, 'inn' => $supplier->inn])->assertRedirect()->assertSessionHasNoErrors();
    } else {
        expect(Supplier::count())->toBe(0);
    }
})->with([[20, 200], [21, 422], [50, 422]]);

test('supplier import skips invalid text fields and reports the exact row', function () {
    $file = Illuminate\Http\UploadedFile::fake()->createWithContent('suppliers.csv', "name;inn\nValid;".str_repeat('1', 20)."\nInvalid;".str_repeat('1', 21));
    $preview = $this->actingAs($this->admin)->postJson(route('suppliers.import'), ['file' => $file])
        ->assertOk()->assertJsonPath('add_count', 1)->assertJsonPath('skip_count', 1)->assertJsonPath('skipped.0.row', 3);
    expect(Supplier::count())->toBe(0);
    $this->postJson(route('suppliers.import-confirm'), ['token' => $preview->json('token')])->assertOk()->assertJsonPath('imported', 1);
    expect(Supplier::pluck('name')->all())->toBe(['Valid']);
});

test('supplier model enforces text limits for other entry points while preserving untouched legacy values', function () {
    expect(fn () => Supplier::create(['name' => 'Invalid', 'inn' => str_repeat('1', 21)]))->toThrow(ValidationException::class);
    $supplier = Supplier::create(['name' => 'Legacy']);
    DB::table('suppliers')->where('id', $supplier->id)->update(['inn' => str_repeat('1', 30)]);
    $supplier->refresh()->update(['is_active' => false]);
    expect(strlen($supplier->fresh()->inn))->toBe(30);
    expect(fn () => $supplier->update(['description' => str_repeat('Т', 501)]))->toThrow(ValidationException::class);
});

test('Telegram supplier administration reports the shared INN error without saving', function () {
    $messages = fakeBot();
    $bot = app(SergiX44\Nutgram\Nutgram::class);
    $message = new SergiX44\Nutgram\Telegram\Types\Message\Message;
    $message->text = 'Vendor, '.str_repeat('1', 21);
    $bot->shouldReceive('message')->andReturn($message);
    $bot->shouldReceive('userId')->andReturn($this->admin->telegram_id);
    (new App\Telegram\Conversations\AdminPanel)->handleAddSupplier($bot);
    expect(Supplier::count())->toBe(0)->and($messages->messages[0]['text'])->toContain('20 символов');
});

test('draft lookups are bounded scoped to owner and load only the chosen project', function () {
    $otherProject = makeProject('Other');
    $this->author->projects()->attach($otherProject);
    $otherSigner = makeUserWithRole('treasurer');
    $otherSigner->projects()->attach($otherProject);
    for ($i = 0; $i < 25; $i++) {
        Supplier::create(['name' => 'Vendor '.$i, 'inn' => (string) $i]);
    }
    $selected = Supplier::first();
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id,
        'payload' => ['type' => 'approval', 'project_id' => $this->project->id, 'supplier_id' => $selected->id]]);
    $this->actingAs($this->author)->get(route('request-drafts.edit', $draft))->assertInertia(fn ($page) => $page
        ->has('suppliers', 1)->has('approversByProject', 1));
    $this->getJson(route('request-drafts.suppliers', [$draft, 'q' => 'vendor']))->assertOk()->assertJsonCount(20, 'options');
    $this->getJson(route('request-drafts.project-options', [$draft, 'project_id' => $otherProject->id]))->assertOk()
        ->assertJsonPath('options.approvers.0.id', $otherSigner->id);
    $this->getJson(route('request-drafts.project-options', [$draft, 'project_id' => makeProject('Hidden')->id]))->assertUnprocessable();
    $this->actingAs($this->admin)->getJson(route('request-drafts.suppliers', $draft))->assertNotFound();
    $this->getJson(route('request-drafts.project-options', [$draft, 'project_id' => $this->project->id]))->assertNotFound();
});

test('financial progress exposes paid amounts independently of tranche count', function () {
    $this->tranche->update(['amount' => 1, 'status' => 'paid']);
    $this->request->tranches()->create(['amount' => 99, 'status' => 'pending']);
    $this->actingAs($this->admin)->get(route('finance.requests'))->assertInertia(fn ($page) => $page
        ->where('requests.data.0.paid_amount', 1)->where('requests.data.0.tranches_paid', 1)->where('requests.data.0.tranches_total', 2));
});

test('supplier search matches Cyrillic case and INN consistently across entry points', function () {
    $supplier = Supplier::create(['name' => 'ПоСТавЩик Кабеля', 'inn' => '998877']);
    expect(Supplier::search('поставщик')->sole()->id)->toBe($supplier->id)
        ->and(Supplier::search('9988')->sole()->id)->toBe($supplier->id);
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'payload' => ['type' => 'approval']]);
    $this->actingAs($this->author)->getJson(route('request-drafts.suppliers', [$draft, 'q' => 'ПОСТАВЩИК']))->assertOk()->assertJsonPath('options.0.id', $supplier->id);
    $this->actingAs($this->director)->getJson(route('supply.suppliers.search', ['q' => 'поставщик']))->assertOk()->assertJsonPath('options.0.id', $supplier->id);
    $this->getJson(route('supply.suppliers.search', ['q' => ['invalid']]))->assertUnprocessable();
});
