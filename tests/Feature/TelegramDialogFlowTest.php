<?php

use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->project = makeProject('Visible project');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->finance = makeUserWithRole('accountant');
    foreach ([$this->owner, $this->signer, $this->finance] as $user) {
        $user->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create(['name' => 'Visible expense', 'project_id' => $this->project->id,
        'applicant_id' => $this->owner->id, 'type' => 'approval', 'status' => 'pending_approval',
        'expected_approval_level' => 1, 'total_price' => 10, 'currency' => 'USD', 'transaction_type' => 'bank',
        'supplier_name' => 'Vendor', 'deadline_date' => today()->addDays(2)]);
    $this->approval = $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
    $this->request->items()->create(['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 10, 'total_price' => 10]);
    $this->tranche = $this->request->tranches()->create(['amount' => 10, 'percent' => 100, 'status' => 'pending', 'due_date' => today()->addDays(2)]);
});

test('approval dialog lists current decisions and opens an authorized card', function () {
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('approvals');
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleFilter');
    $state->callback = 'ma:active';
    $dialog->handleFilter($bot);
    expect($dialog->recordedStep)->toBe('handleDetail');
    $state->callback = 'ma_detail:'.$this->request->id;
    $dialog->handleDetail($bot);
    expect($dialog->ended)->toBeTrue()
        ->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Visible expense');
    $keyboard = end($state->messages)['reply_markup'];
    expect(json_encode($keyboard))->toContain('approve:'.$this->request->id.'_1');
});

test('approval detail does not disclose a foreign project or a revoked account', function (string $change) {
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('approvals');
    $dialog->start($bot);
    if ($change === 'project') {
        $this->signer->projects()->detach();
    }
    if ($change === 'account') {
        $this->signer->update(['is_active' => false]);
    }
    if ($change === 'foreign') {
        $this->request->update(['applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject('Hidden')->id]);
    }
    $state->callback = 'ma_detail:'.$this->request->id;
    $state->messages = [];
    $dialog->handleDetail($bot);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Visible expense');
})->with(['project', 'account', 'foreign']);

test('approval history survives archived requests and renders decisions', function (bool $deleted) {
    $this->approval->update(['status' => 'approved', 'comment' => 'Agreed', 'action_date' => now()]);
    if ($deleted) {
        $this->request->delete();
    }
    [$bot, $state] = flowBot($this->signer);
    $state->callback = 'ma:history';
    $dialog = flowDialog('approvals');
    $dialog->handleFilter($bot);
    expect($state->messages)->not->toBeEmpty();
    if (! $deleted) {
        expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Agreed');
    }
})->with([true, false]);

test('finance dialog separates bank cash project and paid queues', function (string $role, string $status) {
    $actor = makeUserWithRole($role);
    $actor->projects()->attach($this->project);
    $this->request->update(['status' => $status]);
    $other = $this->request->replicate();
    $other->project_id = makeProject('Foreign')->id;
    $other->name = 'Hidden expense';
    $other->save();
    $other->tranches()->create(['amount' => 10, 'status' => 'pending']);
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog('finance');
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleMainChoice');
    $state->callback = $status === 'paid' ? 'fin:paid' : 'fin:pending';
    $dialog->handleMainChoice($bot);
    $messages = collect($state->messages)->pluck('text')->implode('\n');
    expect($messages)->toContain('#'.$this->request->id)->not->toContain('#'.$other->id);
    $state->callback = 'fin:back';
    $status === 'paid' ? $dialog->handlePaidChoice($bot) : $dialog->handleRequestChoice($bot);
    expect($dialog->recordedStep)->toBe('handleMainChoice');
})->with(['accountant', 'treasurer'])->with(['approved', 'paid']);

test('finance payment history uses the last recorded tranche payment date', function () {
    $this->request->update(['status' => 'paid', 'updated_at' => '2026-10-20 12:00:00']);
    $this->request->tranches()->delete();
    $this->request->tranches()->create(['amount' => 5, 'status' => 'paid', 'paid_at' => '2026-10-05 12:00:00']);
    $this->request->tranches()->create(['amount' => 5, 'status' => 'paid', 'paid_at' => '2026-10-07 12:00:00']);
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('finance');

    dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'fin:paid');

    expect(collect($state->messages)->pluck('text')->implode("\n"))
        ->toContain('07.10.2026')->not->toContain('20.10.2026');
});

test('finance dialog refuses access revoked between menu and callback', function () {
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('finance');
    $dialog->start($bot);
    $this->finance->update(['is_active' => false]);
    $state->callback = 'fin:pending';
    $state->messages = [];
    $dialog->handleMainChoice($bot);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('#'.$this->request->id);
});

test('finance export produces a document and cleans temporary storage', function () {
    $this->request->update(['status' => 'approved']);
    [$bot, $state] = flowBot($this->finance);
    $state->callback = 'fin:export';
    $dialog = flowDialog('finance');
    $dialog->handleMainChoice($bot);
    expect($state->documents)->toHaveCount(1)->and(Storage::disk('local')->files('exports'))->toBe([]);
});

test('admin navigation reaches each maintained section', function (string $section, string $step) {
    $admin = makeUserWithRole('superadmin');
    [$bot, $state] = flowBot($admin);
    $dialog = flowDialog('admin');
    $dialog->start($bot);
    $state->callback = 'adm:'.$section;
    $dialog->handleMainChoice($bot);
    expect($state->messages)->not->toBeEmpty()->and($dialog->recordedStep)->toBe($step);
})->with([
    ['manage_pool', 'handlePoolEdit'], ['stats', 'handleMainChoice'],
    ['all_requests', 'handleMainChoice'], ['logs', 'handleMainChoice'],
    ['projects', 'handleProjectAction'], ['suppliers', 'handleSupplierAction'],
]);

test('registration validates name phone and allows cancellation before signature', function () {
    $actor = makeUserWithRole('requester', ['account_status' => 'new']);
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog('registration');
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleLanguage');
    $state->callback = 'lang:ru';
    $dialog->handleLanguage($bot);
    $state->callback = null;
    $state->text = 'Single';
    $dialog->handleFullName($bot);
    expect($dialog->recordedStep)->toBe('handleFullName');
    $state->text = 'Valid Applicant';
    $dialog->handleFullName($bot);
    expect($dialog->recordedStep)->toBe('handlePhone');
    $state->text = 'invalid';
    $dialog->handlePhone($bot);
    expect($dialog->recordedStep)->toBe('handlePhone');
    $state->text = '+998901234567';
    $dialog->handlePhone($bot);
    expect($dialog->recordedStep)->toBe('handleSignature');
    $state->text = '/cancel';
    $dialog->handleSignature($bot);
    expect($dialog->ended)->toBeTrue()->and($actor->fresh()->account_status)->toBe('new');
});

test('payment dialog records a promise with a reason without rewriting the approved deadline', function () {
    $this->request->update(['status' => 'approved']);
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $keyboard = end($state->messages)['reply_markup']->inline_keyboard;
    $state->callback = collect($keyboard)->flatten(1)->first(fn ($button) => str_starts_with($button->callback_data, 'pay:commit:'))->callback_data;
    $dialog->handleChoice($bot);
    expect($dialog->recordedStep)->toBe('handleCommitDate');
    $state->callback = null;
    $state->text = '31.02.2026';
    $dialog->handleCommitDate($bot);
    expect($dialog->promisedDate)->toBeNull();
    $state->text = today()->addDays(7)->format('d.m.Y');
    $dialog->handleCommitDate($bot);
    expect($dialog->recordedStep)->toBe('handleCommitComment');
    $state->text = 'Waiting for bank';
    $dialog->handleCommitComment($bot);
    expect($this->tranche->fresh()->promised_date->toDateString())->toBe(today()->addDays(7)->toDateString())
        ->and($this->tranche->fresh()->due_date->toDateString())->toBe(today()->addDays(2)->toDateString());
});

test('only the current payment keyboard can start a request-wide payment action', function (string $action, string $step) {
    $this->request->update(['status' => 'approved']);
    $next = $this->request->replicate();
    $next->save();
    $next->tranches()->create(['amount' => 10, 'status' => 'pending']);
    [$bot, $state] = flowBot($this->finance);
    $buttons = fn () => collect(end($state->messages)['reply_markup']->inline_keyboard)->flatten(1);
    $callback = fn () => $buttons()->first(fn ($button) => str_starts_with($button->callback_data, 'pay:'.$action))->callback_data;
    $first = flowDialog('payment');
    $first->start($bot, $this->request->id);
    $old = $callback();
    $current = flowDialog('payment');
    $current->start($bot, $next->id);
    $fresh = $callback();

    dialogInput($current, $bot, $state, 'handleChoice', callback: $old);
    expect($current->recordedStep)->toBe('handleChoice');
    dialogInput($current, $bot, $state, 'handleChoice', callback: 'pay:'.$action);
    expect($current->recordedStep)->toBe('handleChoice');
    dialogInput($current, $bot, $state, 'handleChoice', callback: $fresh);
    expect($current->recordedStep)->toBe($step);
})->with([['commit', 'handleCommitDate'], ['reject', 'handleRejectPaymentReason']]);

test('payment proof commits once and rejects an account deactivated before upload', function (bool $revoked) {
    $this->request->update(['status' => 'approved']);
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $state->callback = 'pay_tranche:'.$this->tranche->id;
    $dialog->handleChoice($bot);
    expect($dialog->recordedStep)->toBe('handleProof');
    if ($revoked) {
        $this->finance->update(['is_active' => false]);
    }
    $state->callback = null;
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'proof-file-id';
    $dialog->handleProof($bot);
    expect($this->tranche->fresh()->status)->toBe($revoked ? 'pending' : 'paid');
    if (! $revoked) {
        $dialog->handleProof($bot);
        expect($this->request->fresh()->status)->toBe('paid')
            ->and(\Illuminate\Support\Facades\DB::table('request_effects')->where('event', 'paid')->count())->toBe(1);
    }
})->with([false, true]);

test('management document wizard validates project kind title and specific date before upload', function () {
    $this->owner->update(['signature_path' => 'signatures/owner.png']);
    Storage::disk('local')->put('signatures/owner.png', 'signature');
    [$bot, $state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleProject');
    $state->callback = 'md_project:'.makeProject('Foreign')->id;
    $dialog->handleProject($bot);
    expect($dialog->projectId)->toBeNull();
    $state->callback = 'md_project:'.$this->project->id;
    $dialog->handleProject($bot);
    $state->callback = 'md_kind:invalid';
    $dialog->handleKind($bot);
    expect($dialog->recordedStep)->toBe('handleKind');
    $state->callback = 'md_kind:order';
    $dialog->handleKind($bot);
    $state->callback = null;
    $state->text = str_repeat('a', 256);
    $dialog->handleTitle($bot);
    expect($dialog->recordedStep)->toBe('handleTitle');
    $state->text = 'New order';
    $dialog->handleTitle($bot);
    $state->callback = 'md_effective:specific_date';
    $dialog->handleEffectiveDateMode($bot);
    $state->callback = null;
    $state->text = '31.02.2026';
    $dialog->handleSpecificEffectiveDate($bot);
    expect($dialog->recordedStep)->toBe('handleSpecificEffectiveDate');
    $state->text = today()->addDay()->format('d.m.Y');
    $dialog->handleSpecificEffectiveDate($bot);
    expect($dialog->recordedStep)->toBe('handleUpload')->and($state->documents)->toHaveCount(1);
    $dialog->handleUpload($bot);
    expect($dialog->recordedStep)->toBe('handleUpload')->and(ApprovalRequest::count())->toBe(1);
});

test('supply wizard keeps edits local and commits the selected route once', function () {
    $director = makeUserWithRole('supplier');
    $director->projects()->attach($this->project);
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    [$bot, $state] = flowBot($director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $item = $this->request->items()->first();
    $state->callback = 'edit_qty:'.$item->id;
    $dialog->handleEditChoice($bot);
    $state->callback = null;
    $state->text = '2';
    $dialog->handleNewQty($bot);
    expect((float) $item->fresh()->quantity)->toBe(1.0);
    $state->callback = 'edit_qty:done';
    $dialog->handleEditChoice($bot);
    $state->callback = null;
    $state->text = '5';
    $dialog->handleItemPrice($bot);
    $state->callback = 'cur:USD';
    $dialog->handleCurrency($bot);
    $state->callback = null;
    $state->text = 'Vendor';
    $dialog->handleSupplier($bot);
    $state->callback = 'sup:new';
    $dialog->handleSupplier($bot);
    $state->callback = null;
    $state->text = today()->addDays(3)->format('d.m.Y');
    $dialog->handleDeadline($bot);
    $state->text = today()->format('d.m.Y');
    $dialog->handleFactualDelivery($bot);
    $state->callback = 'tx:bank';
    $dialog->handleTransactionType($bot);
    $state->callback = 'prepay:no';
    $dialog->handlePrepayment($bot);
    $state->callback = 'apr:'.$this->signer->id;
    $dialog->handleApprover($bot);
    $state->callback = 'apr:done';
    $dialog->handleApprover($bot);
    $dialog->handleApprover($bot);
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->type)->toBe('approval')
        ->and((float) $this->request->fresh()->total_price)->toBe(10.0)
        ->and($this->request->fresh()->revision)->toBe(2);
});

test('finance export cleans up after Telegram delivery fails', function () {
    [$bot, $state] = flowBot($this->finance);
    $state->callback = 'fin:export';
    $state->failDocument = true;
    expect(fn () => flowDialog('finance')->handleMainChoice($bot))->toThrow(RuntimeException::class, 'Telegram unavailable');
    expect(Storage::disk('local')->allFiles('exports'))->toBeEmpty();
});

test('approval messages escape user content in lists history and details', function (string $view) {
    $this->request->update(['name' => '<b>Expense & tools</b>', 'supplier_name' => '<Vendor>']);
    $this->project->update(['name' => '<Project>']);
    $this->owner->update(['full_name' => '<Owner>']);
    if ($view === 'history') {
        $this->request->approvals()->update(['status' => 'approved', 'comment' => '<i>Comment</i>', 'action_date' => now()]);
    }
    [$bot, $state] = flowBot($this->signer);
    $state->callback = $view === 'detail' ? 'ma_detail:'.$this->request->id : 'ma:'.$view;
    $dialog = flowDialog('approvals');
    $view === 'detail' ? $dialog->handleDetail($bot) : $dialog->handleFilter($bot);
    $message = collect($state->messages)->pluck('text')->implode('\n');
    expect($message)->toContain('&lt;Project&gt;', '&lt;Owner&gt;', '&lt;b&gt;Expense &amp; tools&lt;/b&gt;')
        ->not->toContain('<Project>', '<Owner>', '<b>Expense');
    if ($view === 'history') {
        expect($message)->toContain('&lt;i&gt;Comment&lt;/i&gt;');
    }
})->with(['active', 'history', 'detail']);

test('registration list uses assigned departments instead of the removed scalar column', function () {
    $this->withoutVite();
    $pending = User::factory()->create(['account_status' => 'pending']);
    $departments = collect(['Accounts', 'Purchasing'])->map(fn ($name) => \App\Models\Department::create(['name' => $name, 'project_id' => $this->project->id]));
    $pending->departments()->sync($departments->pluck('id')->all());
    $admin = User::factory()->role('superadmin')->create();
    $this->actingAs($admin)->get(route('registrations'))->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
        ->has('users.data', 1)->where('users.data.0.department_label', 'Accounts, Purchasing'));
});

test('every administrative callback rejects inactive and non administrative actors', function (string $method, string $callback, string $role) {
    $actor = makeUserWithRole($role);
    if ($role === 'admin') {
        $actor->update(['is_active' => false]);
    }
    [$bot, $state] = flowBot($actor);
    $state->callback = $callback;
    $state->text = 'Unauthorized project';
    $before = [\App\Models\Project::count(), \App\Models\Supplier::count()];
    $dialog = flowDialog('admin');
    $dialog->$method($bot);
    expect($dialog->ended)->toBeTrue()->and($state->messages)->toHaveCount(1)
        ->and($state->messages[0]['text'])->toBe(__('bot.adm_no_access', [], 'ru'))
        ->and([\App\Models\Project::count(), \App\Models\Supplier::count()])->toBe($before);
})->with([
    ['handleMainChoice', 'adm:all_requests'], ['handlePoolEdit', 'pool_edit:1'],
    ['handleUserAction', 'user_action:role'], ['handleSetRole', 'set_role:admin'],
    ['handleSetTitle', 'title'], ['handleManageProjectsChoice', 'projects'],
    ['handleUserProjectToggle', 'toggle:1'], ['handleProjectAction', 'proj_del:add'],
    ['handleConfirmDelete', 'confirm_delete:1'], ['handleAddProject', ''],
])->with(['requester', 'supplier', 'admin']);

test('revoked supplier cannot add or delete suppliers through an active conversation', function (string $method) {
    $actor = makeUserWithRole('supplier', ['is_active' => false]);
    [$bot, $state] = flowBot($actor);
    $state->callback = 'sup_del:add';
    $state->text = 'Unwanted supplier';
    $dialog = flowDialog('admin');
    $dialog->$method($bot);
    expect($dialog->ended)->toBeTrue()->and(\App\Models\Supplier::where('name', $state->text)->exists())->toBeFalse();
})->with(['handleSupplierAction', 'handleAddSupplier']);

test('supplier retains supplier management but cannot open administrative sections', function () {
    [$bot, $state] = flowBot(makeUserWithRole('supplier'));
    $dialog = flowDialog('admin');
    $state->callback = 'adm:suppliers';
    $dialog->handleMainChoice($bot);
    expect($dialog->recordedStep)->toBe('handleSupplierAction')->and($dialog->ended)->toBeFalse();
    $state->callback = 'adm:logs';
    $dialog->handleMainChoice($bot);
    expect($dialog->ended)->toBeTrue();
});

test('registration confirmation preserves data when preview is missing or move fails', function (string $failure) {
    $actor = makeUserWithRole('requester', ['account_status' => 'pending', 'signature_path' => 'signatures/original.png']);
    Storage::disk('local')->put($actor->signature_path, 'original');
    [$bot, $state] = flowBot($actor);
    $state->callback = 'reg:confirm';
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Updated Name';
    $dialog->phone = '+998900001234';
    $dialog->signature_clean_path = 'signatures/temp/new.png';
    if ($failure !== 'missing') {
        Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('move')->once()->andReturnUsing(function () use ($failure) {
            if ($failure === 'exception') {
                throw new RuntimeException('Filesystem unavailable');
            }

            return false;
        });
        Storage::set('local', $disk);
    }
    $dialog->handleConfirm($bot);
    expect($actor->fresh()->full_name)->toBe($actor->full_name)
        ->and($actor->fresh()->signature_path)->toBe('signatures/original.png')
        ->and(Storage::disk('local')->get('signatures/original.png'))->toBe('original');
})->with(['missing', 'false', 'exception']);

test('registration saves signature atomically and stale confirmation preserves it', function () {
    $actor = makeUserWithRole('requester', ['account_status' => 'new']);
    [$bot, $state] = flowBot($actor);
    $state->callback = 'reg:confirm';
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Registered Person';
    $dialog->phone = '+998900001235';
    $dialog->signature_clean_path = 'signatures/temp/new.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'valid signature bytes');
    $dialog->handleConfirm($bot);
    $saved = $actor->fresh();
    expect($saved->account_status)->toBe('pending')->and($saved->full_name)->toBe('Registered Person')
        ->and(Storage::disk('local')->get($saved->signature_path))->toBe('valid signature bytes');
    $dialog->handleConfirm($bot);
    expect($actor->fresh()->signature_path)->toBe($saved->signature_path)
        ->and(Storage::disk('local')->allFiles('signatures'))->toHaveCount(1);
});

test('registration retry removes preview without changing account', function () {
    $actor = makeUserWithRole('requester', ['account_status' => 'new']);
    [$bot, $state] = flowBot($actor);
    $state->callback = 'reg:retry';
    $dialog = flowDialog('registration');
    $dialog->signature_clean_path = 'signatures/temp/retry.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'preview');
    $dialog->handleConfirm($bot);
    expect($dialog->recordedStep)->toBe('handleSignature')->and($dialog->signature_clean_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles('signatures'))->toBeEmpty()->and($actor->fresh()->account_status)->toBe('new');
});

test('registration database failure removes new signature and retains the previous account', function () {
    $actor = makeUserWithRole('requester', ['account_status' => 'pending', 'signature_path' => 'signatures/old.png']);
    Storage::disk('local')->put($actor->signature_path, 'old bytes');
    [$bot, $state] = flowBot($actor);
    $state->callback = 'reg:confirm';
    $dialog = flowDialog('registration');
    $dialog->full_name = 'Replacement Name';
    $dialog->phone = '+998900001236';
    $dialog->signature_clean_path = 'signatures/temp/new.png';
    Storage::disk('local')->put($dialog->signature_clean_path, 'new bytes');
    User::updating(function (User $user) use ($actor) {
        if ($user->id === $actor->id) {
            throw new RuntimeException('Database unavailable');
        }
    });
    $dialog->handleConfirm($bot);
    expect($dialog->ended)->toBeTrue()->and($actor->fresh()->full_name)->toBe($actor->full_name)
        ->and($actor->fresh()->signature_path)->toBe('signatures/old.png')
        ->and(Storage::disk('local')->allFiles('signatures'))->toBe(['signatures/old.png']);
});

test('finance and payment dialogs cover missing protocols failed queues and role restrictions', function (string $protocol) {
    $this->request->update(['status' => 'approved', 'payment_commitment_date' => today(), 'payment_commitment_comment' => 'Expected bank transfer', 'pdf_url' => $protocol === 'absent' ? null : 'protocol.pdf']);
    if ($protocol === 'available') {
        Storage::disk('local')->put('protocol.pdf', '%PDF fixture');
    }
    $this->request->tranches()->update(['status' => 'failed']);
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $state->callback = 'pay:download_pdf';
    $dialog->handleChoice($bot);
    expect(count($state->documents))->toBe($protocol === 'available' ? 1 : 0);
    if ($protocol === 'available') {
        expect($state->documents[0][0]->getResource()->isReadable())->toBeFalse();
    }
    $state->callback = 'pay:reject';
    $dialog->handleChoice($bot);
    expect($dialog->recordedStep)->toBe('handleChoice');
})->with(['absent', 'missing', 'available']);

test('paid finance protocol action uses only paid requests within current projects', function (bool $available) {
    $this->request->update(['status' => 'paid', 'pdf_url' => 'protocol.pdf']);
    if ($available) {
        expect(Storage::disk('local')->put('protocol.pdf', '%PDF fixture'))->toBeTrue();
        clearstatcache(true, Storage::disk('local')->path('protocol.pdf'));
        Storage::disk('local')->assertExists('protocol.pdf');
    }
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('finance');
    $state->callback = 'pay:pdf_'.$this->request->id;
    $dialog->handlePaidChoice($bot);
    expect(count($state->documents))->toBe($available ? 1 : 0)->and($dialog->recordedStep)->toBe('handlePaidChoice');
    if ($available) {
        expect($state->documents[0][0]->getResource()->isReadable())->toBeFalse();
    }
})->with([true, false]);

test('finance empty queues and home button provide usable next steps', function (string $filter) {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('finance');
    $state->callback = 'fin:'.$filter;
    $dialog->handleMainChoice($bot);
    expect($filter === 'back_home' ? $dialog->ended : $dialog->recordedStep === 'handleMainChoice')->toBeTrue();
})->with(['pending', 'paid', 'back_home']);

test('approval pages keep long messages within Telegram limits and show replaced decisions', function (string $view) {
    $long = str_repeat('<&😀', 65);
    $oldest = $this->request->id;
    foreach (range(1, 6) as $index) {
        $request = $this->request->replicate();
        $request->name = $long.' '.$index;
        $request->save();
        $decision = $request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
        if ($view === 'history') {
            $decision->update(['status' => 'approved', 'comment' => 'Archived decision '.str_repeat('&😀', 600), 'action_date' => now()]);
            app(\App\Services\RequestHistory::class)->archive($request);
            $decision->delete();
            $request->increment('revision');
            $oldest = $index === 1 ? $request->id : $oldest;
        }
    }
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: "ma:{$view}");
    $first = collect($state->messages)->pluck('text');
    $keyboard = json_encode(end($state->messages)['reply_markup']);
    expect($first->count())->toBeGreaterThan(1)
        ->and($first->implode(''))->not->toContain("<b>#{$oldest}</b>")
        ->and($keyboard)->toContain("ma:{$view}:2");
    foreach ($first as $page) {
        expect(strlen(mb_convert_encoding($page, 'UTF-16LE', 'UTF-8')) / 2)->toBeLessThanOrEqual(4096);
    }

    $state->messages = [];
    dialogInput($dialog, $bot, $state, 'handleDetail', callback: "ma:{$view}:2");
    $second = collect($state->messages)->pluck('text')->implode('');
    expect($second)->toContain("<b>#{$oldest}</b>")
        ->and(json_encode(end($state->messages)['reply_markup']))->toContain("ma:{$view}:1");
    if ($view === 'history') {
        expect($second)->toContain('Archived decision &amp;');
        $this->signer->projects()->detach();
        $state->messages = [];
        dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'ma:history');
        expect(collect($state->messages)->pluck('text')->implode(''))->not->toContain('Archived decision');
    }
})->with(['active', 'history']);

test('bank payment conflict returns to the refreshed list and accepts a new selection', function () {
    $this->request->update(['status' => 'approved']);
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $callback = 'pay_tranche:'.$this->tranche->id;
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: $callback);
    $oldToken = $dialog->trancheStateToken;
    $this->tranche->update(['comment' => 'Updated by finance']);
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'proof-file-id';

    dialogInput($dialog, $bot, $state, 'handleProof');
    expect($dialog->recordedStep)->toBe('handleChoice')
        ->and($dialog->trancheStateToken)->toBeNull()
        ->and($this->tranche->fresh()->status)->toBe('pending');

    dialogInput($dialog, $bot, $state, 'handleChoice', callback: $callback);
    expect($dialog->trancheStateToken)->not->toBe($oldToken);
    dialogInput($dialog, $bot, $state, 'handleProof');
    expect($this->tranche->fresh()->status)->toBe('paid');
});
