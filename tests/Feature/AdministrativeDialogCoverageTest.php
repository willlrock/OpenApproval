<?php

use App\Models\Project;
use App\Models\Supplier;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    $this->admin = makeUserWithRole('superadmin');
    $this->employee = makeUserWithRole('requester');
    $this->project = makeProject('Existing');
});
test('administrator changes employee role title and project membership through the wizard', function (string $role) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $dialog->start($bot);
    dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:manage_pool');
    dialogInput($dialog, $bot, $state, 'handlePoolEdit', callback: 'pool_edit:'.$this->employee->id);
    dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'set_role:'.$role);
    expect($this->employee->fresh()->role)->toBe($role);
    dialogInput($dialog, $bot, $state, 'handleSetTitle', 'Operations Lead');
    dialogInput($dialog, $bot, $state, 'handleManageProjectsChoice', callback: 'adm:user_projects');
    $grant = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    dialogInput($dialog, $bot, $state, 'handleUserProjectToggle', callback: $grant);
    expect($this->employee->fresh()->title)->toBe('Operations Lead')->and($this->employee->projects()->whereKey($this->project->id)->exists())->toBeTrue();
    $dialog->handleUserProjectToggle($bot);
    expect($this->employee->projects()->whereKey($this->project->id)->exists())->toBeTrue();
    $revoke = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    dialogInput($dialog, $bot, $state, 'handleUserProjectToggle', callback: $revoke);
    expect($this->employee->projects()->whereKey($this->project->id)->exists())->toBeFalse();
})->with(['requester', 'approver', 'supplier', 'accountant', 'treasurer', 'admin']);

test('a project button from another employee does not change the current employee', function () {
    [$bot, $state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $dialog->editingUserId = $this->employee->id;
    dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'adm:user_projects_direct');
    $old = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    $second = makeUserWithRole('requester');
    $dialog->editingUserId = $second->id;
    dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'adm:user_projects_direct');
    $current = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;

    dialogInput($dialog, $bot, $state, 'handleUserProjectToggle', callback: $old);
    expect($second->projects()->count())->toBe(0);
    dialogInput($dialog, $bot, $state, 'handleUserProjectToggle', callback: $current);
    expect($second->projects()->pluck('projects.id')->all())->toBe([$this->project->id]);
});
test('administrator creates and deletes project through explicit confirmation', function () {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleProjectAction', callback: 'proj_del:add');
    dialogInput($dialog, $bot, $state, 'handleAddProject', 'New operation');
    $project = Project::where('name', 'New operation')->sole();
    dialogInput($dialog, $bot, $state, 'handleProjectAction', callback: 'proj_del:'.$project->id);
    expect($dialog->recordedStep)->toBe('handleConfirmDelete');
    dialogInput($dialog, $bot, $state, 'handleConfirmDelete', callback: 'proj_confirm_del:'.$project->id);
    expect(Project::whereKey($project->id)->exists())->toBeFalse();
});
test('supplier management creates updates and deletes a directory entry', function () {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleSupplierAction', callback: 'sup_del:add');
    dialogInput($dialog, $bot, $state, 'handleAddSupplier', 'Directory Vendor, 123456789');
    $supplier = Supplier::where('name', 'Directory Vendor')->sole();
    expect($supplier->inn)->toBe('123456789');
    dialogInput($dialog, $bot, $state, 'handleSupplierAction', callback: 'sup_del:'.$supplier->id);
    expect(Supplier::whereKey($supplier->id)->exists())->toBeTrue();
    dialogInput($dialog, $bot, $state, 'handleSupplierAction', callback: 'sup_confirm:'.$supplier->id);
    expect(Supplier::whereKey($supplier->id)->exists())->toBeFalse();
});

test('administrative statistics delayed queues and audit logs display safe text and positive elapsed hours', function (string $section) {
    $this->project->update(['name' => 'Project <safe>']);
    $this->employee->update(['full_name' => 'Employee <safe>']);
    foreach (['pending_approval', 'pending_supply', 'approved'] as $status) {
        $request = \App\Models\ApprovalRequest::create(['name' => 'Equipment <safe>', 'type' => $status === 'pending_supply' ? 'supply' : 'approval', 'status' => $status, 'applicant_id' => $this->employee->id, 'project_id' => $this->project->id, 'total_price' => 10, 'currency' => 'USD']);
        $request->forceFill(['updated_at' => now()->subDays(3)])->save();
        $request->tranches()->create(['amount' => 10, 'status' => 'pending']);
        // The journal (shared with the website) lists decisions only; statistics need waiting approvals.
        $request->approvals()->create(['level' => 1, 'approver_id' => $this->employee->id, 'status' => $section === 'logs' ? 'rejected' : 'pending', 'notified_at' => now()->subHours(30), 'action_date' => now(), 'comment' => 'Comment <safe>']);
    }
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:'.$section);
    $text = collect($state->messages)->pluck('text')->implode('\n');
    expect($dialog->ended)->toBeTrue()->and($text)->toContain('&lt;safe&gt;')->not->toContain('<safe>', '-30', '-72');
})->with(['stats', 'all_requests', 'logs']);

test('administrative edit handlers ignore unrelated events without mutating directory entries', function (string $method, bool $callback) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, $method, callback: $callback ? 'unrelated' : null);
    expect(Project::count())->toBe(1)->and(Supplier::count())->toBe(0)->and($this->employee->fresh()->role)->toBe('requester');
})->with(['handleMainChoice', 'handlePoolEdit', 'handleUserAction', 'handleSetRole', 'handleSetTitle', 'handleManageProjectsChoice', 'handleUserProjectToggle', 'handleProjectAction', 'handleConfirmDelete', 'handleSupplierAction', 'handleAddSupplier', 'handleAddProject'])->with([true, false]);

test('administrative editing handles missing users invalid roles and hierarchy restrictions', function (string $case) {
    [$bot,$state] = flowBot($case === 'hierarchy' ? makeUserWithRole('admin') : $this->admin);
    $dialog = flowDialog('admin');
    $dialog->editingUserId = $case === 'missing' ? 999999 : $this->employee->id;
    dialogInput($dialog, $bot, $state, 'handleSetRole', callback: 'set_role:'.($case === 'invalid' ? 'undefined' : 'superadmin'));
    expect($this->employee->fresh()->role)->toBe($case === 'valid' ? 'superadmin' : 'requester');
})->with(['missing', 'invalid', 'hierarchy']);

test('administrative changes report validation and service failures without mutating accounts', function (string $method, bool $validation) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $dialog->editingUserId = $this->employee->id;
    $mock = $this->mock(\App\Services\UserAdministration::class)->shouldReceive($method === 'handleUserProjectToggle' ? 'toggleProject' : 'update')->once();
    $mock->andThrow($validation ? \Illuminate\Validation\ValidationException::withMessages(['role' => 'Unavailable change']) : new RuntimeException('Database unavailable'));
    $callback = $method === 'handleSetRole' ? 'set_role:approver' : null;
    if ($method === 'handleUserProjectToggle') {
        dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'adm:user_projects_direct');
        $callback = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    }
    dialogInput($dialog, $bot, $state, $method, $method === 'handleSetTitle' ? 'New title' : null, $callback);
    expect($this->employee->fresh()->role)->toBe('requester')->and($this->employee->fresh()->title)->toBeNull()->and($this->employee->projects()->count())->toBe(0);
})->with(['handleSetRole', 'handleSetTitle', 'handleUserProjectToggle'])->with([true, false]);

test('administrative directory prompts handle missing short and duplicate names', function (string $method, string $text) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, $method, $text);
    expect(Project::count())->toBe(1)->and(Supplier::count())->toBe(0)->and($state->messages)->not->toBeEmpty();
})->with([['handleAddProject', ''], ['handleAddProject', 'a'], ['handleAddProject', 'Existing'], ['handleAddSupplier', ''], ['handleAddSupplier', 'a']]);

test('administrative back controls and missing records return to usable menus', function (string $method, string $callback) {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, $method, callback: $callback);
    expect($state->messages)->not->toBeEmpty()->and(Project::count())->toBe(1);
})->with([['handlePoolEdit', 'pool_edit:back'], ['handlePoolEdit', 'pool_edit:999999'], ['handleSetRole', 'set_role:back'], ['handleProjectAction', 'proj_del:back'], ['handleProjectAction', 'proj_del:999999'], ['handleConfirmDelete', 'proj_confirm_del:back'], ['handleSupplierAction', 'sup_del:back'], ['handleUserProjectToggle', 'adm:back_home']]);

test('administrative start refuses inactive accounts and unavailable roles', function (bool $inactive) {
    $actor = $inactive ? $this->admin : $this->employee;
    if ($inactive) {
        $actor->update(['is_active' => false]);
    }[$bot,$state] = flowBot($actor);
    $dialog = flowDialog('admin');
    $dialog->start($bot);
    expect($dialog->ended)->toBeTrue();
})->with([true, false]);
test('administrative broadcast menu dispatches the broadcast conversation', function () {
    [$bot,$state] = flowBot($this->admin);
    $target = dialogRouteTarget($bot, \App\Telegram\Conversations\BroadcastNotification::class);
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'adm:broadcast');
    expect($dialog->ended)->toBeTrue()->and($target->started)->toBeTrue();
});
test('administrative direct project action and skip-title controls preserve the selected employee', function () {
    [$bot,$state] = flowBot($this->admin);
    $dialog = flowDialog('admin');
    $dialog->editingUserId = $this->employee->id;
    dialogInput($dialog, $bot, $state, 'handleUserAction', callback: 'adm:user_projects_direct');
    expect($dialog->recordedStep)->toBe('handleUserProjectToggle');
    dialogInput($dialog, $bot, $state, 'handleSetTitle', '/skip');
    expect($this->employee->fresh()->title)->toBeNull();
});

it('preserves literal directory names while escaping only Telegram output', function (string $kind) {
    $actor = makeUserWithRole('superadmin');
    [$bot,$state] = flowBot($actor);
    $dialog = flowDialog('admin');
    $name = 'A & B <Trading>';
    dialogInput($dialog, $bot, $state, $kind === 'project' ? 'handleAddProject' : 'handleAddSupplier', $name);
    $model = $kind === 'project' ? \App\Models\Project::class : \App\Models\Supplier::class;
    expect($model::where('name', $name)->exists())->toBeTrue()->and(json_encode($state->messages))->toContain('A &amp; B &lt;Trading&gt;');
})->with(['project', 'supplier']);
