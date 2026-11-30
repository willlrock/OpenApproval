<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    $this->admin = makeUserWithRole('superadmin');
    $this->employee = makeUserWithRole('supplier');
    $this->project = makeProject();
});

it('returns an administrator to a valid menu from expired directory screens', function (string $case) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    if ($case === 'unknown') {
        dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:unknown');
    }
    if ($case === 'missing') {
        $dialog->editingUserId = 999;
        dialogInput($dialog, $bot, $state, 'handleManageProjectsChoice', callback: 'adm:user_projects');
    }
    if ($case === 'back') {
        dialogInput($dialog, $bot, $state, 'handleUserProjectToggle', callback: 'pool_edit:'.$this->employee->id);
    }
    if ($case === 'empty') {
        dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:all_requests');
    }
    if ($case === 'supplier') {
        dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:manage_pool');
    }
    expect($state->messages)->not->toBeEmpty();
})->with(['unknown', 'missing', 'back', 'empty', 'supplier']);

it('refuses project deletion when requests still depend on the directory', function () {
    ApprovalRequest::create(['name' => 'History', 'type' => 'approval', 'status' => 'rejected', 'applicant_id' => $this->employee->id, 'project_id' => $this->project->id]);
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleConfirmDelete', callback: 'proj_confirm_del:'.$this->project->id);
    expect($this->project->fresh())->not->toBeNull()->and($state->messages)->not->toBeEmpty();
});

it('handles an administrator being unlinked immediately after authorization', function (string $entry) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $dialog->editingUserId = $this->employee->id;
    $callback = null;
    if ($entry === 'handleUserProjectToggle') {
        dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'adm:user_projects_direct');
        $callback = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    }
    $adminId = $this->admin->id;
    \App\Models\User::retrieved(function ($user) use ($adminId) {
        if ($user->id === $adminId) {
            DB::table('users')->where('id', $adminId)->update(['telegram_id' => null]);
        }
    });
    dialogInput($dialog, $bot, $state, $entry, 'New title', $callback);
    expect($this->employee->fresh()->title)->toBeNull()->and($this->employee->projects()->count())->toBe(0);
})->with(['handleSetTitle', 'handleUserProjectToggle']);

it('reports access revoked during Telegram project deletion without archiving the project', function () {
    [$bot, $state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $this->partialMock(\App\Services\ApprovalWorkflowLock::class)->shouldReceive('acquire')->once()
        ->andReturnUsing(fn () => $this->admin->fresh()->update(['is_active' => false]));

    dialogInput($dialog, $bot, $state, 'handleConfirmDelete', callback: 'proj_confirm_del:'.$this->project->id);

    expect((bool) $this->project->fresh()->is_active)->toBeTrue()
        ->and(end($state->messages)['text'])->toBe(__('bot.adm_no_access', [], $this->admin->lang ?? 'ru'));
});

it('renders unavailable directory identities safely in administrative history', function () {
    $request = ApprovalRequest::create(['name' => 'Legacy history', 'type' => 'approval', 'status' => 'rejected', 'applicant_id' => $this->employee->id, 'project_id' => $this->project->id]);
    $request->approvals()->create(['approver_id' => $this->employee->id, 'level' => 1, 'status' => 'rejected', 'action_date' => now()]);
    $id = $this->employee->id;
    $scopes = \App\Models\User::getAllGlobalScopes();
    \App\Models\User::addGlobalScope('unavailable-directory', fn ($query) => $query->where('users.id', '!=', $id));
    try {
        [$bot,$state] = flowBot($this->admin);
        $dialog = flowDialog('admin');
        dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:all_requests');
        dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:logs');
        expect(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Legacy history')->not->toContain($this->employee->full_name);
    } finally {
        \App\Models\User::setAllGlobalScopes($scopes);
    }
});
