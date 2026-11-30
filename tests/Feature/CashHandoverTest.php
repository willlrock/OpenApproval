<?php

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\RequestEffects;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $project = makeProject();
    $this->recipient = makeUserWithRole('requester');
    $this->finance = makeUserWithRole('treasurer');
    $this->finance->projects()->attach($project);
    $this->request = ApprovalRequest::create([
        'name' => 'Cash handover', 'type' => 'approval', 'status' => 'approved',
        'applicant_id' => $this->recipient->id, 'project_id' => $project->id,
        'currency' => 'UZS', 'total_price' => 100, 'transaction_type' => 'cash',
    ]);
    $this->tranche = $this->request->tranches()->create(['amount' => 60, 'status' => 'pending']);
    $this->other = $this->request->tranches()->create(['amount' => 40, 'status' => 'pending']);
    $this->financeUrl = route('finance.tranches.update', [$this->request, $this->tranche]);
    $this->recipientUrl = route('requests.cash-handover', [$this->request, $this->tranche]);
});

function cashHandoverBot(User $user): FakeNutgram
{
    $sender = new TelegramUser;
    $sender->id = $user->telegram_id;
    $chat = new Chat;
    $chat->id = $sender->id;
    $bot = FakeNutgram::instance()->setCommonUser($sender)->setCommonChat($chat);
    app()->instance(Nutgram::class, $bot);
    require base_path('routes/telegram.php');

    return $bot;
}

test('preparation is unpaid and only the assigned recipient can confirm it from Telegram', function () {
    $staleToken = $this->tranche->stateToken();
    $this->actingAs($this->finance)->put($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $staleToken, 'pickup_note' => 'Касса <1>',
    ])->assertSessionHasNoErrors();
    $this->tranche->refresh();
    $token = $this->tranche->cash_handover['token'];
    expect($this->tranche->status)->toBe('pending')->and($this->tranche->paid_at)->toBeNull();
    $this->get(route('finance.requests', ['tranche_status' => 'cash_ready']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.tranches_cash_ready', 1)
            ->where('requests.data.0.tranches_paid', 0));
    $this->putJson($this->financeUrl, [
        'operation' => 'cash_manual', 'state_token' => $staleToken, 'manual_reason' => 'Выдано у кассы',
    ])->assertUnprocessable()->assertJsonValidationErrors('state_token');
    $this->putJson($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->stateToken(),
    ])->assertUnprocessable()->assertJsonValidationErrors('operation');

    $effect = DB::table('request_effects')->where('event', 'like', 'cash-ready:%')->sole();
    $failedBot = Mockery::mock(Nutgram::class);
    $failedBot->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('Telegram unavailable'));
    app()->instance(Nutgram::class, $failedBot);
    expect(fn () => app(RequestEffects::class)->deliver($effect->id))->toThrow(RuntimeException::class);

    $receiverBot = cashHandoverBot($this->recipient);
    app(RequestEffects::class)->deliver($effect->id);
    $callback = 'cash:confirm:'.$this->tranche->id.':'.$token;
    $receiverBot->assertCalled('sendMessage')->assertRaw(function ($request) use ($callback) {
        $message = FakeNutgram::getActualData($request);
        expect((int) $message['chat_id'])->toBe($this->recipient->telegram_id)
            ->and($message['text'])->toContain('60.00 UZS', 'Касса &lt;1&gt;');

        return $message['reply_markup']['inline_keyboard'][0][0]['callback_data'] === $callback;
    });

    $outsider = makeUserWithRole('requester');
    cashHandoverBot($outsider)->hearCallbackQueryData($callback)->reply()->assertCalled('answerCallbackQuery');
    expect($this->tranche->fresh()->status)->toBe('pending');
    $bot = cashHandoverBot($this->recipient);
    $bot->hearCallbackQueryData($callback)->reply()->assertCalled('answerCallbackQuery');
    $bot->hearCallbackQueryData($callback)->reply()->assertCalled('answerCallbackQuery');
    expect($this->tranche->fresh()->status)->toBe('paid')
        ->and($this->request->fresh()->status)->toBe('approved')
        ->and(DB::table('request_audit_events')->where('event', 'cash_confirmed')->count())->toBe(1);
});

test('manual settlement notifies the recipient and preserves their dispute with or without a reason', function (array $reasonInput, ?string $expectedReason) {
    $this->other->update(['status' => 'paid', 'paid_at' => now()]);
    $state = $this->tranche->stateToken();
    $this->actingAs($this->finance)->putJson($this->financeUrl, ['status' => 'paid', 'state_token' => $state])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->put($this->financeUrl, [
        'operation' => 'cash_manual', 'state_token' => $state,
    ] + $reasonInput)->assertSessionHasNoErrors();
    $this->tranche->refresh();
    $paidAt = $this->tranche->paid_at;
    $token = $this->tranche->cash_handover['token'];
    expect($this->request->fresh()->status)->toBe('paid')
        ->and($this->tranche->cash_handover['manual_reason'])->toBe($expectedReason);

    $receiverBot = cashHandoverBot($this->recipient);
    app(RequestEffects::class)->deliver(DB::table('request_effects')->where('event', 'like', 'cash-manual:%')->sole()->id);
    $callback = 'cash:dispute:'.$this->tranche->id.':'.$token;
    $receiverBot->assertCalled('sendMessage')->assertRaw(function ($request) use ($callback, $paidAt) {
        $message = FakeNutgram::getActualData($request);
        expect((int) $message['chat_id'])->toBe($this->recipient->telegram_id)
            ->and($message['text'])->toContain($this->finance->full_name, '60.00 UZS', $paidAt->format('d.m.Y H:i'));

        return $message['reply_markup']['inline_keyboard'][0][0]['callback_data'] === $callback;
    });
    $this->postJson($this->recipientUrl, ['action' => 'dispute', 'token' => $token])->assertForbidden();
    cashHandoverBot($this->recipient)->hearCallbackQueryData($callback)->reply()->assertCalled('answerCallbackQuery');
    expect($this->tranche->fresh()->paid_at->equalTo($paidAt))->toBeTrue();
    $this->assertDatabaseHas('request_audit_events', ['event' => 'cash_disputed', 'actor_id' => $this->recipient->id]);
    $this->actingAs($this->recipient)->post($this->recipientUrl, ['action' => 'dispute', 'token' => $token])->assertSessionHasNoErrors();
    expect(DB::table('request_audit_events')->where('event', 'cash_disputed')->count())->toBe(1);

    $financeSpy = fakeBot();
    app(RequestEffects::class)->deliver(DB::table('request_effects')->where('event', 'like', 'cash-disputed:%')->sole()->id);
    expect($financeSpy->messagesTo($this->finance->telegram_id)[0]['text'])->toContain('оспорил выдачу', '60.00 UZS')
        ->and($financeSpy->messages)->toHaveCount(1);
    $this->actingAs($this->finance)->get(route('finance.requests', ['tranche_status' => 'cash_disputed']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.tranches_cash_disputed', 1)
            ->where('requests.data.0.status', 'paid'));
    $this->get(route('finance.requests', ['tranche_status' => 'paid']))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.tranches_paid', 2));
})->with([
    'omitted' => [[], null],
    'blank' => [['manual_reason' => '   '], null],
    'provided' => [['manual_reason' => 'Нет связи у кассы'], 'Нет связи у кассы'],
]);

test('rejection invalidates a pickup button and a later preparation gets a new one', function () {
    $this->actingAs($this->finance)->put($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->stateToken(),
    ])->assertSessionHasNoErrors();
    $old = $this->tranche->fresh()->cash_handover['token'];
    $this->put($this->financeUrl, [
        'operation' => 'rejection', 'state_token' => $this->tranche->fresh()->stateToken(), 'failure_reason' => 'Касса закрыта',
    ])->assertSessionHasNoErrors();
    $this->put($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->fresh()->stateToken(),
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->recipient)->postJson($this->recipientUrl, ['action' => 'confirm', 'token' => $old])
        ->assertUnprocessable()->assertJsonValidationErrors('cash_handover');
    expect($this->tranche->fresh()->status)->toBe('pending');
    $spy = fakeBot();
    $effect = DB::table('request_effects')->where('event', 'like', 'cash-ready:%')->orderBy('id')->first();
    app(RequestEffects::class)->deliver($effect->id);
    expect($spy->messages)->toBeEmpty();

    $this->request->update(['status' => 'cancelled']);
    $detail = route('requests.detail', ['id' => $this->request->id, 'section' => 'payments']);
    $this->get($detail)->assertInertia(fn (AssertableInertia $page) => $page->where('request.tranches.0.cash_handover', null));
    $effect = DB::table('request_effects')->where('event', 'like', 'cash-ready:%')->latest('id')->first();
    app(RequestEffects::class)->deliver($effect->id);
    expect($spy->messages)->toBeEmpty();
});

test('finance can choose a request participant who can confirm from the web without Telegram', function () {
    $otherParticipant = makeUserWithRole('requester', ['telegram_id' => null]);
    $this->request->update(['supply_applicant_id' => $otherParticipant->id]);
    $this->other->update(['status' => 'paid', 'paid_at' => now()]);
    $outsider = makeUserWithRole('requester');
    $this->actingAs($this->finance)->putJson($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->stateToken(), 'cash_recipient_id' => $outsider->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('cash_recipient_id');
    $this->actingAs($this->finance)->put($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->stateToken(), 'cash_recipient_id' => $otherParticipant->id,
    ])->assertSessionHasNoErrors();
    $spy = fakeBot();
    app(RequestEffects::class)->deliver(DB::table('request_effects')->where('event', 'like', 'cash-ready:%')->sole()->id);
    expect($spy->messages)->toBeEmpty();
    $token = $this->tranche->fresh()->cash_handover['token'];
    $detail = route('requests.detail', ['id' => $this->request->id, 'section' => 'payments']);
    $this->actingAs($this->recipient)->get($detail)->assertInertia(fn (AssertableInertia $page) => $page
        ->missing('request.tranches.0.cash_handover.action_token'));
    $this->postJson($this->recipientUrl, ['action' => 'confirm', 'token' => $token])->assertForbidden();

    $this->actingAs($otherParticipant)->get($detail)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('request.tranches.0.cash_handover.action_token', $token));
    $this->post($this->recipientUrl, ['action' => 'confirm', 'token' => $token])->assertSessionHasNoErrors();
    expect($this->tranche->fresh()->status)->toBe('paid')->and($this->request->fresh()->status)->toBe('paid');
    $this->assertDatabaseHas('request_effects', ['approval_request_id' => $this->request->id, 'event' => 'paid']);
});

test('cash preparation rejects inactive recipients without scheduling a handover', function () {
    $this->recipient->update(['is_active' => false]);

    $this->actingAs($this->finance)->putJson($this->financeUrl, [
        'operation' => 'cash_ready', 'state_token' => $this->tranche->stateToken(),
    ])->assertUnprocessable()->assertJsonValidationErrors('cash_recipient_id');

    expect($this->tranche->fresh()->cash_handover)->toBeNull();
    expect(DB::table('request_effects')->where('event', 'like', 'cash-ready:%')->exists())->toBeFalse();
});

test('payment export distinguishes a ready handover and a dispute without changing payment state', function () {
    $this->tranche->update(['cash_handover' => ['prepared_at' => now()->toDateTimeString()]]);
    $this->other->update(['status' => 'paid', 'cash_handover' => ['disputed_at' => now()->toDateTimeString()]]);
    $export = new \App\Exports\TranchesExport($this->finance);

    expect($export->map($this->tranche)[8])->toBe('Готово к выдаче')
        ->and($export->map($this->other)[8])->toBe('Выдача оспорена')
        ->and($this->other->fresh()->status)->toBe('paid');
});
