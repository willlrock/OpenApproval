<?php

use App\Models\ApprovalRequest;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
require_once __DIR__.'/../../app/Helpers/telegram.php';
beforeEach(function () {
    seedRoles();
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->director = makeUserWithRole('supplier');
    foreach ([$this->owner, $this->signer, $this->director] as $a) {
        $a->projects()->attach($this->project);
    }$this->request = ApprovalRequest::create(['name' => 'Decision fixture', 'type' => 'approval', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'status' => 'pending_approval', 'expected_approval_level' => 1]);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'status' => 'pending', 'level' => 1]);
});
test('rejection wizard validates actor revision and rejection reason', function (string $case) {
    [$bot,$state] = flowBot($case === 'foreign' ? $this->owner : $this->signer);
    $dialog = flowDialog('reject');
    $dialog->start($bot, $this->request->id, $case === 'stale' ? 2 : 1);
    if (in_array($case, ['foreign', 'stale'])) {
        expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->status)->toBe('pending_approval');

        return;
    }
    dialogInput($dialog, $bot, $state, 'handleComment', '');
    expect($this->request->fresh()->status)->toBe('pending_approval');
    if ($case === 'revoked') {
        $this->signer->update(['is_active' => false]);
    }
    dialogInput($dialog, $bot, $state, 'handleComment', 'Invalid business expense');
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->status)->toBe($case === 'revoked' ? 'pending_approval' : 'rejected');
})->with(['valid', 'foreign', 'stale', 'revoked']);
test('approval comment wizard separates cancellation from explicit approval without a comment', function (string $case) {
    [$bot,$state] = flowBot($this->signer);
    $dialog = flowDialog('comment');
    $dialog->start($bot, $this->request->id);
    if ($case === 'revoked') {
        $this->signer->update(['is_active' => false]);
    }
    $callback = match ($case) {
        'button' => 'global:cancel',
        'skip', 'revoked' => 'approve_comment_skip:'.$this->request->id.':1',
        'stale' => 'approve_comment_skip:'.$this->request->id.':2',
        default => null,
    };
    $text = match ($case) {
        'text' => 'Verified expense',
        'cancel' => '/cancel',
        default => null,
    };
    dialogInput($dialog, $bot, $state, 'handleComment', $text, $callback);
    expect($dialog->ended)->toBe($case !== 'stale')
        ->and($this->request->fresh()->status)->toBe(in_array($case, ['text', 'skip'], true) ? 'approved' : 'pending_approval');
})->with(['text', 'cancel', 'button', 'skip', 'revoked', 'stale']);
test('supply cancellation wizard records reason or refuses stale state', function (bool $stale) {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('cancel_supply');
    $dialog->start($bot, $this->request->id);
    if ($stale) {
        $this->request->update(['revision' => 2]);
    }
    dialogInput($dialog, $bot, $state, 'handleReason', 'No longer required');
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->status)->toBe($stale ? 'pending_supply' : 'cancelled');
})->with([true, false]);
