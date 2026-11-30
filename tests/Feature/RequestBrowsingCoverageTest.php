<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject('Project <safe>');
    $this->owner->projects()->attach($this->project);
    $this->request = ApprovalRequest::create(['name' => 'Private <expense>', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'type' => 'approval', 'status' => 'approved', 'total_price' => 10, 'currency' => 'USD', 'transaction_type' => 'bank', 'supplier_name' => 'Vendor']);
});
test('own request filters periods details and summary preserve visibility', function (string $status, string $period) {
    $this->request->update(['status' => $status]);
    if ($period === 'last_month') {
        $this->request->forceFill(['created_at' => today()->subMonthNoOverflow()])->save();
    }
    $signer = makeUserWithRole('approver');
    $this->request->approvals()->create(['approver_id' => $signer->id, 'status' => 'approved', 'level' => 1, 'action_date' => now(), 'comment' => 'Comment <safe>']);
    $this->request->tranches()->create(['amount' => 10, 'status' => 'paid', 'comment' => 'Paid <safe>', 'due_date' => today()]);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    $dialog->start($bot);
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: 'filter:'.$status);
    dialogInput($dialog, $bot, $state, 'handlePeriod', callback: 'period:'.$period);
    expect($dialog->recordedStep)->toBe('handleDetail');
    dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
    $text = collect($state->messages)->pluck('text')->implode('\n');
    expect($dialog->ended)->toBeTrue()->and($text)->toContain('&lt;expense&gt;', 'Comment &lt;safe&gt;', 'Paid &lt;safe&gt;')->not->toContain('Private <expense>');
})->with(['approved', 'rejected', 'pending_supply', 'approval_paused'])->with(['all', 'month', 'last_month', 'year']);
test('request detail hides foreign IDs and revoked accounts', function (string $reason) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    if ($reason === 'foreign') {
        $this->request->update(['applicant_id' => makeUserWithRole('requester')->id]);
    }
    if ($reason === 'revoked') {
        $this->owner->update(['is_active' => false]);
    }
    if ($reason === 'deleted') {
        $this->request->delete();
    }
    dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Private', 'Vendor');
})->with(['foreign', 'revoked', 'deleted']);
test('request lists split long results and keep detail keyboard on final message', function () {
    for ($i = 0; $i < 35; $i++) {
        $copy = $this->request->replicate();
        $copy->name = str_repeat('Long equipment ', 15);
        $copy->save();
    }
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    $dialog->statusFilter = 'all';
    dialogInput($dialog, $bot, $state, 'handlePeriod', callback: 'period:all');
    expect(count($state->messages))->toBeGreaterThan(1);
    foreach ($state->messages as $message) {
        expect(mb_strlen($message['text']))->toBeLessThanOrEqual(4096);
    }
    expect(end($state->messages)['reply_markup'])->not->toBeNull();
});
test('own request statistics include approved totals', function () {
    $this->request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()]);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: 'filter:stats');
    expect($dialog->recordedStep)->toBe('handleFilter')->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('10.00');
});

test('own request statistics follow the recorded approval date and include paid requests', function () {
    $this->request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()]);
    $changes = [
        ['paid', 120, now()->startOfMonth()->subHour(), now()],
        ['paid', 300, now()->startOfMonth(), now()->startOfMonth()->subDay()],
    ];
    foreach ($changes as [$status, $amount, $approvedAt, $updatedAt]) {
        $request = $this->request->replicate();
        $request->forceFill(['status' => $status, 'total_price' => $amount, 'updated_at' => $updatedAt])->save();
        $request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'approved', 'action_date' => $approvedAt]);
    }
    [$bot, $state] = flowBot($this->owner);
    dialogInput(flowDialog('requests'), $bot, $state, 'handleFilter', callback: 'filter:stats');
    $text = collect($state->messages)->pluck('text')->implode("\n");

    expect($text)->toContain(__('bot.my_stats_month', ['sum' => '310.00 USD'], $this->owner->lang ?? 'ru'));
});
test('stats menu and each metric view use visible request boundaries', function (string $choice, string $lang) {
    $this->owner->update(['lang' => $lang]);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('stats');
    $dialog->start($bot);
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: $choice === 'project' ? 'stats:project:'.$this->project->id : 'stats:'.$choice);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('USD', '10.00');
})->with(['general', 'month', 'year', 'project'])->with(['ru', 'en']);

test('request browsing and statistics handle a revoked or deleted account on every entry', function (string $kind, string $method, string $callback, bool $deleted) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog($kind);
    if ($deleted) {
        $this->owner->update(['telegram_id' => null]);
    } else {
        $this->owner->update(['is_active' => false]);
    }
    dialogInput($dialog, $bot, $state, $method, callback: $callback);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Private');
})->with([['requests', 'start', ''], ['requests', 'handleFilter', 'filter:all'], ['requests', 'handlePeriod', 'period:all'], ['requests', 'handleDetail', 'detail:1'], ['stats', 'start', ''], ['stats', 'handleChoice', 'stats:general']])->with([true, false]);

test('request browsing empty periods and back navigation recover without a stale detail state', function (string $choice) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    $this->request->delete();
    dialogInput($dialog, $bot, $state, 'handlePeriod', callback: 'period:all');
    expect($dialog->recordedStep)->toBe('handleFilter');
    dialogInput($dialog, $bot, $state, $choice === 'period' ? 'handlePeriod' : 'handleFilter', callback: $choice === 'period' ? 'period:back' : 'filter:back_to_menu');
    expect($dialog->recordedStep)->toBe('handleFilter')->and($dialog->ended)->toBeFalse();
})->with(['period', 'filter']);

test('browsing ignores unexpected input without disclosing request details', function (string $kind, string $method, string $input, bool $callback) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, $callback ? null : $input, $callback ? $input : null);
    expect(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Private')->and(ApprovalRequest::count())->toBe(1);
})->with([
    ['requests', 'handleFilter', 'unrelated', true], ['requests', 'handleFilter', 'text', false], ['requests', 'handleFilter', '/cancel', false],
    ['requests', 'handlePeriod', 'unrelated', true], ['requests', 'handlePeriod', 'text', false], ['requests', 'handlePeriod', '/cancel', false],
    ['requests', 'handleDetail', 'unrelated', true], ['requests', 'handleDetail', 'text', false], ['requests', 'handleDetail', '/cancel', false],
    ['approvals', 'handleFilter', 'unrelated', true], ['approvals', 'handleFilter', 'text', false], ['approvals', 'handleDetail', 'unrelated', true], ['approvals', 'handleDetail', 'text', false],
]);

test('approval inbox empty state and back controls return to filter selection', function (string $method, string $callback) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, $method, callback: $callback);
    expect($dialog->recordedStep)->toBe('handleFilter');
})->with([['handleFilter', 'ma:active'], ['handleFilter', 'ma:back'], ['handleDetail', 'ma:back']]);

test('approval history handles long rejected histories with missing amounts dates and comments', function () {
    for ($i = 0; $i < 7; $i++) {
        $request = $i === 0 ? $this->request : $this->request->replicate();
        $request->name = 'History entry '.$i;
        $request->total_price = null;
        $request->save();
        $request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'rejected', 'comment' => 'Declined <safe>']);
    }
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: 'ma:history');
    expect($dialog->recordedStep)->toBe('handleDetail')->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Declined &lt;safe&gt;');
});

test('paused approval detail offers route recovery to the responsible applicant', function () {
    $this->request->update(['status' => 'approval_paused']);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'ma_detail:'.$this->request->id);
    $keyboards = array_filter(collect($state->messages)->pluck('reply_markup')->all());
    expect($dialog->ended)->toBeTrue()->and(json_encode($keyboards))->toContain('recover_route:'.$this->request->id);
});

test('approval inbox rechecks revoked access on every entrypoint', function (string $method) {
    [$bot,$state] = flowBot($this->owner);
    $this->owner->update(['is_active' => false]);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, $method, callback: 'ma:active');
    expect($dialog->ended)->toBeTrue();
})->with(['start', 'handleFilter']);
test('approval history tolerates a request deleted between selection and eager loading', function () {
    $this->request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()]);
    $id = $this->request->id;
    \App\Models\RequestApproval::retrieved(fn () => \Illuminate\Support\Facades\DB::table('approval_requests')->where('id', $id)->update(['deleted_at' => now()]));
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: 'ma:history');
    expect($dialog->recordedStep)->toBe('handleDetail')->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Private');
});
test('request details render decided approval history across request types', function (string $type, string $status) {
    $this->request->update(['type' => $type, 'transaction_type' => null]);
    $signer = makeUserWithRole('approver', ['title' => 'Lead']);
    $this->request->approvals()->create(['approver_id' => $signer->id, 'status' => $status, 'level' => 1, 'action_date' => now(), 'comment' => 'Decision <safe>']);
    [$bot,$state] = flowBot($this->owner);
    foreach (['requests' => 'detail:', 'approvals' => 'ma_detail:'] as $kind => $prefix) {
        $dialog = flowDialog($kind);
        dialogInput($dialog, $bot, $state, 'handleDetail', callback: $prefix.$this->request->id);
    }
    expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Decision &lt;safe&gt;');
})->with(['supply', 'management_document'])->with(['approved', 'rejected']);
test('unpriced active approvals show a missing amount without failing', function () {
    $this->request->update(['status' => 'pending_approval', 'total_price' => null, 'expected_approval_level' => 1]);
    $signer = makeUserWithRole('approver');
    $signer->projects()->attach($this->project);
    $this->request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    [$bot,$state] = flowBot($signer);
    $dialog = flowDialog('approvals');
    dialogInput($dialog, $bot, $state, 'handleFilter', callback: 'ma:active');
    expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('—');
});
test('unpriced own requests show a missing amount in their list', function () {
    $this->request->update(['total_price' => null]);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    dialogInput($dialog, $bot, $state, 'handlePeriod', callback: 'period:all');
    expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('—');
});
test('statistics show paid activity in the selected period', function () {
    $this->request->tranches()->create(['amount' => 10, 'status' => 'paid', 'paid_at' => now()]);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('stats');
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'stats:month');
    expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('USD: 10.00');
});

test('own details tolerate an unavailable pending approver and a cash transaction', function () {
    $signer = makeUserWithRole('approver');
    $this->request->update(['transaction_type' => 'cash']);
    $this->request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    $scopes = \App\Models\User::getAllGlobalScopes();
    \App\Models\User::addGlobalScope('unavailable-directory', fn ($query) => $query->where('users.id', '!=', $signer->id));
    try {
        [$bot,$state] = flowBot($this->owner);
        $dialog = flowDialog('requests');
        dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
        expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain($signer->full_name);
    } finally {
        \App\Models\User::setAllGlobalScopes($scopes);
    }
});
