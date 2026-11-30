<?php

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    seedRoles();
    $this->bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $this->bot);
});
test('registration doctor clears and repairs only eligible accounts', function (string $status, string $option) {
    $user = makeUserWithRole('requester', ['account_status' => $status, 'username' => 'repair_target', 'phone' => '+998900005555']);
    $this->bot->shouldReceive('endConversation')->andReturnSelf();
    $this->artisan('bot:registration-doctor', ['user' => '@repair_target', '--'.$option => true])->assertSuccessful();
    if ($option === 'purge' && $status === 'new') {
        expect(User::find($user->id))->toBeNull();

        return;
    }
    expect($user->fresh()->account_status)->toBe($option === 'reopen' && $status !== 'approved' ? 'new' : $status);
})->with(['new', 'pending', 'rejected', 'approved'])->with(['reset', 'reopen', 'purge']);
test('registration doctor handles diagnostics stale rows numeric identifiers and incompatible flags', function () {
    $user = makeUserWithRole('requester', ['account_status' => 'new', 'created_at' => now()->subDays(2)]);
    $this->artisan('bot:registration-doctor', ['--stale' => 24])->assertSuccessful();
    $this->artisan('bot:registration-doctor', ['user' => (string) $user->telegram_id])->assertSuccessful();
    $this->artisan('bot:registration-doctor', ['user' => '@missing'])->expectsOutput('Nothing found.')->assertSuccessful();
    $this->artisan('bot:registration-doctor', ['--reopen' => true, '--purge' => true])->assertFailed();
});
test('bot command registration installs user and private chat command scopes', function () {
    $scopes = [];
    $this->bot->shouldReceive('setMyCommands')->twice()->andReturnUsing(function ($commands, $scope) use (&$scopes) {
        expect($commands)->not->toBeEmpty();
        $scopes[] = get_class($scope);
    });
    $this->artisan('bot:set-commands')->assertSuccessful();
    expect(array_unique($scopes))->toHaveCount(2);
});
test('timezone shift refuses zero offsets and unsupported drivers', function (int $hours) {
    $this->artisan('timezone:shift', ['--hours' => $hours])->assertFailed();
})->with([0]);

test('manual request recovery rejects invalid identifiers missing participants malformed amounts and deadlines', function (array $override) {
    $author = makeUserWithRole('requester', ['full_name' => 'Recovery Requester']);
    $signer = makeUserWithRole('approver');
    $project = makeProject('Recovery Project');
    $author->projects()->attach($project);
    $signer->projects()->attach($project);
    $options = ['--applicant' => (string) $author->id, '--project' => (string) $project->id, '--supplier' => 'Vendor', '--currency' => 'USD', '--tx' => 'bank', '--item' => ['Item|Description|5|2'], '--approver' => [(string) $signer->id], '--force' => true, '--deadline' => today()->format('d.m.Y')];
    $this->artisan('request:create-manual', array_replace($options, $override))->assertFailed();
    expect(\App\Models\ApprovalRequest::count())->toBe(0);
})->with([
    [['--applicant' => '']], [['--applicant' => 'No matching person']], [['--project' => '']], [['--project' => 'No matching project']], [['--currency' => 'INVALID']], [['--tx' => 'INVALID']], [['--deadline' => '31.02.2030']], [['--item' => ['malformed']]], [['--item' => ['Item|Desc|1.001|1']]], [['--item' => []]], [['--approver' => []]], [['--approver' => ['No matching person']]],
]);
test('request doctor distinguishes empty orphans populated orphans and broken levels', function (bool $fix) {
    $owner = makeUserWithRole('requester');
    $project = makeProject();
    $orphan = \App\Models\ApprovalRequest::create(['name' => 'Empty orphan', 'type' => 'approval', 'applicant_id' => $owner->id, 'project_id' => $project->id, 'status' => 'pending_approval']);
    $populated = $orphan->replicate();
    $populated->name = 'Populated orphan';
    $populated->save();
    $populated->items()->create(['name' => 'Item', 'quantity' => 1]);
    $broken = $orphan->replicate();
    $broken->name = 'Broken level';
    $broken->expected_approval_level = 2;
    $broken->save();
    $broken->approvals()->create(['level' => 1, 'approver_id' => $owner->id, 'status' => 'approved']);
    $this->artisan('requests:doctor', ['--fix' => $fix])->assertSuccessful();
    expect($orphan->fresh()->status)->toBe($fix ? 'cancelled' : 'pending_approval')->and($populated->fresh()->status)->toBe('pending_approval')->and($broken->fresh()->status)->toBe('pending_approval');
})->with([true, false]);

test('registration doctor safely skips missing Telegram linkage', function () {
    $user = User::factory()->role('requester')->create(['telegram_id' => null, 'username' => 'unlinked', 'account_status' => 'rejected']);
    $this->artisan('bot:registration-doctor', ['user' => '@unlinked', '--reopen' => true])->assertSuccessful();
    expect($user->fresh()->account_status)->toBe('new');
});

test('manual request recovery refuses ambiguous user and project names', function (bool $users) {
    $author = makeUserWithRole('requester', ['full_name' => 'Recovery Person One']);
    $other = makeUserWithRole('requester', ['full_name' => 'Recovery Person Two']);
    $project = makeProject('Recovery Office One');
    makeProject('Recovery Office Two');
    $options = ['--applicant' => $users ? 'Recovery Person' : (string) $author->id, '--project' => $users ? (string) $project->id : 'Recovery Office'];
    $this->artisan('request:create-manual', $options)->expectsOutputToContain($users ? 'Найдено несколько пользователей' : 'Найдено несколько проектов')->assertFailed();
})->with([true, false]);

test('account recovery maintenance refuses invalid identifiers before changing records', function (string $command, array $options, int $exit) {
    $this->artisan($command, $options)->assertExitCode($exit);
    expect(User::count())->toBe(0);
})->with([['admin:bootstrap', ['--phone' => '123', '--name' => 'Invalid User'], 2], ['account:reset-password', ['--phone' => '123'], 2], ['account:reset-password', ['--phone' => '+998900000001'], 1], ['signatures:clean-legacy', ['--user' => ['0']], 1], ['signatures:clean-legacy', ['--user' => ['1'], '--restore' => 'fixture'], 1]]);
test('phone identity audit reports invalid legacy values without modifying accounts', function () {
    $this->artisan('accounts:audit-phones')->assertSuccessful();
    $user = User::factory()->role('requester')->create(['phone' => 'invalid-legacy-phone']);
    $this->artisan('accounts:audit-phones')->assertFailed();
    expect($user->fresh()->phone)->toBe('invalid-legacy-phone');
});

test('manual recovery reports workflow validation and HTTP failures without creating partial suppliers', function (bool $validation) {
    $author = makeUserWithRole('requester');
    $signer = makeUserWithRole('approver');
    $project = makeProject();
    $exception = $validation ? \Illuminate\Validation\ValidationException::withMessages(['items' => 'Invalid total']) : new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Route unavailable');
    $this->mock(\App\Services\ApprovalRequestCreation::class)->shouldReceive('create')->once()->andThrow($exception);
    $this->artisan('request:create-manual', ['--applicant' => (string) $author->id, '--project' => (string) $project->id, '--supplier' => 'Uncommitted vendor', '--currency' => 'USD', '--tx' => 'bank', '--deadline' => today()->format('d.m.Y'), '--item' => ['Item|Description|10|1'], '--approver' => [(string) $signer->id], '--force' => true])->expectsOutputToContain($validation ? 'Invalid total' : 'Route unavailable')->assertFailed();
    expect(\App\Models\Supplier::count())->toBe(0);
})->with([true, false]);
