<?php

use App\Http\Controllers\Settings\PasswordController;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Models\ApprovalRequest;
use App\Services\ApprovalDecisionHistory;
use App\Services\PhoneIdentity;
use App\Services\RequestEventMessage;
use App\Services\TelegramHtmlMessage;
use App\Services\UserAdministration;
use App\Telegram\Conversations\RecordSupplyDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('a password update rechecks a previously validated credential against the locked current user', function () {
    $user = makeUserWithRole('requester', ['password' => 'Earlier-Credential-2026']);
    $stale = clone $user;
    $user->update(['password' => 'Concurrent-Credential-2026']);
    $request = PasswordUpdateRequest::create('/settings/password', 'PUT', [
        'current_password' => 'Earlier-Credential-2026', 'password' => 'Unwanted-Credential-2026',
    ]);
    $request->setUserResolver(fn () => $stale);
    $request->setLaravelSession(app('session')->driver());
    expect(fn () => app(PasswordController::class)->update($request))->toThrow(ValidationException::class);
    expect(Hash::check('Concurrent-Credential-2026', $user->fresh()->password))->toBeTrue();
});

test('recovery issuance rechecks approval after resolving a stale phone match', function () {
    $admin = makeUserWithRole('superadmin');
    $user = makeUserWithRole('requester', ['phone' => '998901234567']);
    $this->mock(PhoneIdentity::class)->shouldReceive('matches')->once()->andReturnUsing(function () use ($user, $admin) {
        app(UserAdministration::class)->update($admin, $user->id, ['account_status' => 'pending']);

        return new Illuminate\Database\Eloquent\Collection([$user]);
    });
    $bot = Mockery::mock(SergiX44\Nutgram\Nutgram::class);
    $bot->shouldNotReceive('sendMessage');
    app()->instance(SergiX44\Nutgram\Nutgram::class, $bot);
    $this->post(route('password.email'), ['phone' => $user->phone])->assertRedirect()->assertSessionHas('status');
    expect(DB::table('web_password_recoveries')->count())->toBe(0);
});

test('a stale inactive history reader receives no records or total count', function () {
    $user = makeUserWithRole('approver');
    $user->update(['is_active' => false]);
    $history = app(ApprovalDecisionHistory::class)->paginate(Illuminate\Http\Request::create('/'), $user);
    expect($history->total())->toBe(0)->and($history->items())->toBe([]);
});

test('HTML pagination rejects invalid encoding nesting entities and oversized indivisible fragments', function (string $html) {
    expect(fn () => app(TelegramHtmlMessage::class)->pages($html))->toThrow(InvalidArgumentException::class);
})->with(["\xFF", str_repeat('<b>', 17).str_repeat('</b>', 17), '&unknownentity;', '&#'.str_repeat('0', 2100).'65;']);

test('delivery dialogs handle unavailable requests cancellation and repeat entry without mutating payments', function () {
    $actor = makeUserWithRole('supplier', ['lang' => 'en']);
    $owner = makeUserWithRole('requester');
    $project = makeProject();
    $actor->projects()->attach($project);
    $request = ApprovalRequest::create(['type' => 'approval', 'status' => 'paid', 'project_id' => $project->id,
        'applicant_id' => $actor->id, 'supply_applicant_id' => $owner->id, 'name' => 'Receipt edge cases']);
    [$bot, $state] = flowBot($actor);
    $make = fn () => new class extends RecordSupplyDelivery
    {
        use RecordsDialogState;
    };
    $missing = $make();
    $missing->start($bot, 999999);
    expect($missing->ended)->toBeTrue();
    $dialog = $make();
    $state->callback = 'record_delivery:'.$request->id;
    $bot->shouldReceive('answerCallbackQuery')->andThrow(new SergiX44\Nutgram\Telegram\Exceptions\TelegramException(
        'Bad Request: query is too old and response timeout expired or query ID is invalid', 400));
    $dialog->start($bot, $request->id);
    expect($dialog->recordedStep)->toBe('handleDate');
    dialogInput($dialog, $bot, $state, 'handleDate', 'Cancel');
    expect($dialog->ended)->toBeTrue()->and($request->fresh()->factual_delivery_date)->toBeNull();
    $dialog = $make();
    $state->callback = null;
    $dialog->start($bot, $request->id);
    dialogInput($dialog, $bot, $state, 'handleConfirm', 'unexpected text');
    expect($dialog->ended)->toBeFalse()->and($request->fresh()->factual_delivery_date)->toBeNull();
    dialogInput($dialog, $bot, $state, 'handleDate', today()->format('d.m.Y'));
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_no:'.$dialog->confirmationToken);
    expect($dialog->ended)->toBeTrue()->and($request->fresh()->factual_delivery_date)->toBeNull();
    $request->update(['factual_delivery_date' => today()->toDateString()]);
    $already = $make();
    $already->start($bot, $request->id);
    expect($already->ended)->toBeTrue()->and($state->messages[array_key_last($state->messages)]['text'])->toContain('already recorded');
    expect($request->fresh()->status)->toBe('paid');
});

test('eligible receipt buttons are reachable from both Telegram request details and delivery events include their date', function () {
    $actor = makeUserWithRole('supplier');
    $owner = makeUserWithRole('requester');
    $project = makeProject();
    $actor->projects()->attach($project);
    $request = ApprovalRequest::create(['type' => 'approval', 'status' => 'paid', 'project_id' => $project->id,
        'applicant_id' => $actor->id, 'supply_applicant_id' => $owner->id, 'name' => 'Receipt action']);
    $request->approvals()->create(['approver_id' => $actor->id, 'level' => 1, 'status' => 'approved']);
    foreach (['requests', 'approvals'] as $name) {
        [$bot, $state] = flowBot($actor);
        $dialog = flowDialog($name);
        dialogInput($dialog, $bot, $state, 'handleDetail', callback: ($name === 'approvals' ? 'ma_detail:' : 'detail:').$request->id);
        $buttons = collect($state->messages)->flatMap(fn ($message) => $message['reply_markup']?->inline_keyboard ?? [])
            ->flatten(1)->pluck('callback_data');
        expect($buttons)->toContain('record_delivery:'.$request->id);
    }
    expect(app(RequestEventMessage::class)->text($request, 'delivered', ['factual_delivery_date' => '2026-10-29'], 'ru'))
        ->toContain('29.10.2026');
});
