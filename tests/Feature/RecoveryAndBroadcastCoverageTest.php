<?php

use App\Models\ApprovalRequest;
use App\Models\TelegramBroadcast;
use App\Services\ApprovalRouteRecovery;
use App\Services\TelegramBroadcastService;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->owner->projects()->attach($this->project);
    $this->request = ApprovalRequest::create(['name' => 'Paused route', 'type' => 'approval', 'status' => 'approval_paused', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
});
test('route recovery handles stale revision and an account unlinked during the wizard', function (bool $unlinked) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('recover');
    if ($unlinked) {
        $this->owner->update(['telegram_id' => null]);
    }
    $dialog->start($bot, $this->request->id, 2);
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->status)->toBe('approval_paused');
})->with([true, false]);
test('route recovery paginates candidates and preserves explicit signer order', function () {
    $signers = collect();
    for ($i = 0; $i < 11; $i++) {
        $u = makeUserWithRole('approver');
        $u->projects()->attach($this->project);
        $signers->push($u);
    }
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('recover');
    $dialog->start($bot, $this->request->id, 1);
    foreach ([$signers[0]->id, $signers[1]->id] as $id) {
        dialogInput($dialog, $bot, $state, 'handle', callback: "route:{$this->request->id}:1:{$dialog->sequence}:add:$id");
    }
    dialogInput($dialog, $bot, $state, 'handle', callback: "route:{$this->request->id}:1:{$dialog->sequence}:up:{$signers[1]->id}");
    expect($dialog->approvers)->toBe([$signers[1]->id, $signers[0]->id]);
    dialogInput($dialog, $bot, $state, 'handle', callback: "route:{$this->request->id}:1:{$dialog->sequence}:page:1");
    expect($dialog->page)->toBe(1);
});
test('route recovery reports business validation errors without losing history', function () {
    [$bot,$state] = flowBot($this->owner);
    $this->mock(ApprovalRouteRecovery::class)->shouldReceive('editor')->once()->andThrow(\Illuminate\Validation\ValidationException::withMessages(['approvers' => 'Route unavailable']));
    $dialog = flowDialog('recover');
    $dialog->start($bot, $this->request->id, 1);
    expect($dialog->ended)->toBeTrue()->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Route unavailable');
});
test('broadcast wizard refuses inactive administrator and non administrative accounts', function (string $method) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('broadcast');
    dialogInput($dialog, $bot, $state, $method, 'Notice');
    expect($dialog->ended)->toBeTrue()->and(TelegramBroadcast::count())->toBe(0);
})->with(['start', 'handleText', 'handleConfirmation']);
test('broadcast wizard handles cancellation empty text expired buttons and no recipients', function (string $case) {
    $admin = makeUserWithRole('admin');
    [$bot,$state] = flowBot($admin);
    $dialog = flowDialog('broadcast');
    if ($case === 'empty_recipients') {
        $draft = TelegramBroadcast::create(['created_by' => $admin->id, 'admin_chat_id' => $admin->telegram_id, 'text' => 'Notice', 'recipients' => []]);
        $this->mock(TelegramBroadcastService::class)->shouldReceive('createDraft')->once()->andReturn($draft);
        dialogInput($dialog, $bot, $state, 'handleText', 'Notice');
        expect($draft->fresh()->status)->toBe('cancelled');
    } elseif ($case === 'expired') {
        dialogInput($dialog, $bot, $state, 'handleConfirmation', callback: 'broadcast:send:999999');
        expect($dialog->ended)->toBeFalse();
    } elseif ($case === 'cancel_callback') {
        dialogInput($dialog, $bot, $state, 'handleText', callback: 'broadcast:cancel');
        expect($dialog->ended)->toBeTrue();
    } elseif ($case === 'cancel_text') {
        dialogInput($dialog, $bot, $state, 'handleText', '/cancel');
        expect($dialog->ended)->toBeTrue();
    } else {
        dialogInput($dialog, $bot, $state, 'handleText', '');
        expect($dialog->recordedStep)->toBeNull();
    }
    expect(TelegramBroadcast::where('status', 'queued')->count())->toBe(0);
})->with(['empty_recipients', 'expired', 'cancel_callback', 'cancel_text', 'empty_text']);
test('rejected request editing offers only the owners revision URL', function (bool $allowed) {
    $this->request->update(['status' => $allowed ? 'rejected' : 'approved']);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('edit_rejected');
    $dialog->start($bot, $this->request->id);
    expect($dialog->ended)->toBeTrue()->and(str_contains(collect($state->messages)->pluck('text')->implode('\n'),route('request-submissions.show',$this->request->id)))->toBe($allowed);
})->with([true, false]);
