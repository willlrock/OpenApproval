<?php

use App\Jobs\Deadline\NotifyOverdueRequestsJob;
use App\Jobs\Deadline\NotifyPaymentDeadlinesJob;
use App\Jobs\Deadline\NotifySupplyDeadlinesJob;
use App\Models\ApprovalRequest;
use App\Models\Supplier;
use App\Services\DeadlineNotifier;
use App\Services\RequestEffects;
use App\Services\RequestEventMessage;
use App\Services\TrancheWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
require_once __DIR__.'/../../app/Helpers/telegram.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->messages = fakeBot();
    $this->project = makeProject();
    $this->author = makeUserWithRole('requester');
    $this->finance = makeUserWithRole('accountant');
    $this->director = makeUserWithRole('supplier');
    $this->signer = makeUserWithRole('approver');
    foreach ([$this->author, $this->finance, $this->director, $this->signer] as $user) {
        $user->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create([
        'applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'name' => 'Test request', 'type' => 'approval', 'status' => 'approved',
        'total_price' => 150, 'currency' => 'UZS', 'transaction_type' => 'bank',
        'supplier_name' => 'Vendor', 'deadline_date' => today()->addDay(),
    ]);
    $this->item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 150, 'total_price' => 150]);
});

test('rejected payments stay reachable in the unpaid finance queue', function () {
    $this->request->tranches()->create(['amount' => 150, 'status' => 'failed']);
    [$bot, $state] = flowBot($this->finance);
    flowDialog('finance')->start($bot, 'pending');
    expect(collect($state->messages)->pluck('text')->implode("\n"))->toContain('Неоплаченные заявки', 'Оплата отклонена')
        ->not->toContain('Все заявки оплачены');
    expect(json_encode(end($state->messages)['reply_markup']))->toContain('pay_manage:'.$this->request->id);
});

test('an empty finance queue only describes the queue', function () {
    $this->request->update(['status' => 'paid']);
    [$bot, $state] = flowBot($this->finance);
    flowDialog('finance')->start($bot, 'pending');
    expect(collect($state->messages)->pluck('text')->implode("\n"))->toContain('Нет неоплаченных заявок')
        ->not->toContain('Все заявки оплачены');
});

test('author cards localize status and offer only permitted actions', function (string $status, string $label, bool $canEdit, bool $canDelete) {
    $this->request->update(['status' => $status]);
    [$bot, $state] = flowBot($this->author);
    dialogInput(flowDialog('requests'), $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
    expect(collect($state->messages)->pluck('text')->implode("\n"))->toContain($label)->not->toContain($status);
    $keyboard = json_encode(end($state->messages)['reply_markup']);
    expect(str_contains($keyboard, 'edit_rejected:'))->toBe($canEdit)
        ->and(str_contains($keyboard, 'del_req:'))->toBe($canDelete);
})->with([
    ['paid', 'Полностью оплачена', false, false],
    ['revision_requested', 'На доработке', true, false],
    ['rejected', 'Отклонена', true, true],
    ['draft', 'Черновик', false, false],
    ['cancelled', 'Отменена', false, true],
]);

test('author cards distinguish rejected tranches and escape their reason', function () {
    $this->request->tranches()->create(['amount' => 150, 'status' => 'failed', 'failure_reason' => 'Нет <бюджета>']);
    [$bot, $state] = flowBot($this->author);
    dialogInput(flowDialog('requests'), $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
    expect(collect($state->messages)->pluck('text')->implode("\n"))->toContain('Оплата отклонена', 'Нет &lt;бюджета&gt;')
        ->not->toContain('⏳ 1.', 'Нет <бюджета>');
});

test('approval failures never confirm saved comments or a saved decision', function (bool $accessFailure) {
    $this->request->update(['status' => 'pending_approval']);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
    [$bot, $state] = flowBot($this->signer);
    $error = $accessFailure ? ValidationException::withMessages(['error' => 'Нет действующих полномочий в проекте.']) : new RuntimeException('Database unavailable');
    $this->mock(App\Services\ApprovalWorkflow::class)->shouldReceive('approve')->once()->andThrow($error);
    $dialog = flowDialog('comment');
    $dialog->requestId = $this->request->id;
    dialogInput($dialog, $bot, $state, 'handleComment', 'Test comment');
    $text = collect($state->messages)->pluck('text')->implode("\n");
    expect($text)->not->toContain('Комментарий сохранён', 'Решение сохранено', 'Данные сохранены')
        ->and($this->request->fresh()->status)->toBe('pending_approval');
    expect($text)->toContain($accessFailure ? 'Нет действующих полномочий' : 'временной ошибки сервиса');
})->with([false, true]);

test('a successful approval confirms the committed comment and decision', function () {
    $this->request->update(['status' => 'pending_approval']);
    $approval = $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('comment');
    $dialog->requestId = $this->request->id;
    dialogInput($dialog, $bot, $state, 'handleComment', 'Agreed');
    expect($approval->fresh()->comment)->toBe('Agreed')->and($approval->fresh()->status)->toBe('approved')
        ->and(collect($state->messages)->pluck('text')->implode("\n"))->toContain('Решение сохранено');
});

test('supply conversion stores payment and delivery deadlines separately without claiming delivery', function () {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    [$bot, $state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $dialog->supplierId = Supplier::create(['name' => 'Vendor'])->id;
    $dialog->currency = 'UZS';
    $dialog->transactionType = 'bank';
    $dialog->approvers = [$this->signer->id];
    $dialog->itemPrices = [$this->item->id => 150];
    dialogInput($dialog, $bot, $state, 'handleDeadline', today()->addDays(2)->format('d.m.Y'));
    expect($dialog->recordedStep)->toBe('handleSupplyDeadline');
    dialogInput($dialog, $bot, $state, 'handleSupplyDeadline', today()->addDays(5)->format('d.m.Y'));
    expect($dialog->recordedStep)->toBe('handleFactualDelivery');
    dialogInput($dialog, $bot, $state, 'handleFactualDelivery', callback: 'conv_delivery:pending');
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    $request = $this->request->fresh();
    expect($dialog->ended)->toBeTrue()->and($request->type)->toBe('approval')
        ->and($request->deadline_date->toDateString())->toBe(today()->addDays(2)->toDateString())
        ->and($request->deadline_from_supplier->toDateString())->toBe(today()->addDays(5)->toDateString())
        ->and($request->factual_delivery_date)->toBeNull()
        ->and($request->tranches()->sole()->due_date->toDateString())->toBe(today()->addDays(2)->toDateString());
});

test('actual supply dates accept the past and reject the future', function (int $offset, bool $valid) {
    [$bot, $state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    dialogInput($dialog, $bot, $state, 'handleFactualDelivery', today()->addDays($offset)->format('d.m.Y'));
    expect($dialog->factualDeliveryDate)->toBe($valid ? today()->addDays($offset)->toDateString() : null)
        ->and($dialog->recordedStep)->toBe($valid ? 'handleTransactionType' : null);
})->with([[-1, true], [0, true], [1, false]]);

test('supply reminders reach both initiators once even when the director is also a supplier', function (bool $overdue) {
    $inactive = makeUserWithRole('supplier', ['is_active' => false]);
    $this->request->update(['applicant_id' => $this->director->id, 'supply_applicant_id' => $this->author->id,
        'deadline_from_supplier' => today()->addDays($overdue ? -1 : 1)]);
    $job = $overdue ? new NotifyOverdueRequestsJob : new NotifySupplyDeadlinesJob;
    $job->handle(app(DeadlineNotifier::class));
    expect($this->messages->messagesTo($this->author->telegram_id))->toHaveCount(1)
        ->and($this->messages->messagesTo($this->director->telegram_id))->toHaveCount(1)
        ->and($this->messages->messagesTo($inactive->telegram_id))->toBeEmpty();
})->with([false, true]);

test('payment reminders use calendar days in the recipient language', function (int $offset, string $lang, string $timing) {
    $this->travelTo(today()->setTime(17, 0));
    $this->finance->update(['lang' => $lang]);
    $this->request->tranches()->create(['amount' => 150, 'status' => 'pending', 'due_date' => today()->addDays($offset)]);
    (new NotifyPaymentDeadlinesJob)->handle(app(DeadlineNotifier::class));
    expect($this->messages->messagesTo($this->finance->telegram_id))->toHaveCount(1);
    expect($this->messages->messagesTo($this->finance->telegram_id)[0]['text'])->toContain($timing)->not->toContain(':timing', ':days');
})->with([[0, 'ru', 'сегодня'], [1, 'ru', 'завтра'], [2, 'ru', 'через 2 дн.'], [0, 'en', 'today'], [1, 'en', 'tomorrow'], [2, 'en', 'in 2 days']]);

test('failed payment reminders retain the rejection reason for upcoming and overdue payments', function (bool $overdue, string $lang) {
    $this->finance->update(['lang' => $lang]);
    $this->request->tranches()->create(['amount' => 150, 'status' => 'failed', 'due_date' => today()->addDays($overdue ? -1 : 1), 'failure_reason' => 'Нет <бюджета>']);
    ($overdue ? new NotifyOverdueRequestsJob : new NotifyPaymentDeadlinesJob)->handle(app(DeadlineNotifier::class));
    $text = $this->messages->messagesTo($this->finance->telegram_id)[0]['text'];
    expect($text)->toContain('Нет &lt;бюджета&gt;', $lang === 'ru' ? 'Оплата ранее отклонена' : 'Payment was previously rejected')
        ->not->toContain('запланируйте оплату', 'Please schedule');
})->with([false, true])->with(['ru', 'en']);

test('changing a failed payment promise reports the date change and preserves the rejection context', function () {
    $tranche = $this->request->tranches()->create(['amount' => 150, 'status' => 'failed', 'failure_reason' => 'Нет бюджета']);
    app(TrancheWorkflow::class)->promise($this->finance, $this->request->id, today()->addDays(2)->toDateString(), 'Новая дата');
    $effect = DB::table('request_effects')->sole();
    $payload = json_decode($effect->payload, true);
    expect($payload['operation'])->toBe('promise');
    app(RequestEffects::class)->deliver($effect->id);
    $text = $this->messages->messagesTo($this->author->telegram_id)[0]['text'];
    expect($text)->toContain('Обещанная дата оплаты изменена', 'Причина изменения даты', 'Новая дата', 'Нет бюджета')
        ->not->toContain('Оплата транша отклонена', 'Отказ в оплате не отменяет');
    expect($tranche->fresh()->status)->toBe('failed');
});

test('legacy payment events without operation metadata use a neutral update heading', function () {
    $text = app(RequestEventMessage::class)->text($this->request, 'tranche:1:legacy', [
        'tranche_id' => 1, 'tranche_status' => 'failed', 'promised_date' => today()->addDays(2)->toDateString(), 'reason' => 'Changed date',
    ], 'ru');
    expect($text)->toStartWith('💳 Обновлён платёж')->not->toContain('Оплата транша отклонена');
});

test('long rejection reasons remain readable across valid Telegram pages', function (bool $financeView) {
    foreach (range(1, 5) as $index) {
        $this->request->tranches()->create(['amount' => 30, 'status' => 'failed', 'failure_reason' => str_repeat('<Причина> & ', 80)]);
    }
    [$bot, $state] = flowBot($financeView ? $this->finance : $this->author);
    if ($financeView) {
        flowDialog('payment')->start($bot, $this->request->id);
    } else {
        dialogInput(flowDialog('requests'), $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);
    }
    expect(count($state->messages))->toBeGreaterThan(1);
    foreach ($state->messages as $index => $message) {
        expect(intdiv(strlen(mb_convert_encoding($message['text'], 'UTF-16LE', 'UTF-8')), 2))->toBeLessThanOrEqual(2000);
        $dom = new DOMDocument;
        expect($dom->loadXML('<root>'.$message['text'].'</root>'))->toBeTrue();
        if ($index !== array_key_last($state->messages)) {
            expect($message['reply_markup'])->toBeNull();
        }
    }
    expect(end($state->messages)['reply_markup'])->not->toBeNull();
})->with([false, true]);

test('editing a comment with an unchanged promise does not announce another date change', function () {
    $date = today()->addDays(2)->toDateString();
    $tranche = $this->request->tranches()->create(['amount' => 150, 'status' => 'failed', 'failure_reason' => 'No budget', 'promised_date' => $date]);
    app(TrancheWorkflow::class)->update($this->finance, $this->request->id, $tranche->id, [
        'status' => 'failed', 'promised_date' => $date, 'comment' => 'Updated comment',
    ]);
    $effect = DB::table('request_effects')->sole();
    $payload = json_decode($effect->payload, true);
    expect($payload['operation'])->toBe('update');
    $text = app(RequestEventMessage::class)->text($this->request, $effect->event, $payload, 'ru');
    expect($text)->toStartWith('💳 Обновлён платёж')->not->toContain('Обещанная дата оплаты изменена', 'Оплата транша отклонена');
});

test('invalid promised supply dates leave the wizard on the same step', function (string $date) {
    [$bot, $state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->recordedStep = 'handleSupplyDeadline';
    dialogInput($dialog, $bot, $state, 'handleSupplyDeadline', $date);
    expect($dialog->recordedStep)->toBe('handleSupplyDeadline')
        ->and($dialog->supplierDeadlineDate)->toBeNull()
        ->and($this->request->fresh()->deadline_from_supplier)->toBeNull();
})->with(['bad date', '01.01.2000']);

test('unrelated delivery buttons cannot confirm or clear actual delivery', function () {
    [$bot, $state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->factualDeliveryDate = today()->toDateString();
    $dialog->recordedStep = 'handleFactualDelivery';
    dialogInput($dialog, $bot, $state, 'handleFactualDelivery', callback: 'unrelated:button');
    expect($dialog->factualDeliveryDate)->toBe(today()->toDateString())
        ->and($dialog->recordedStep)->toBe('handleFactualDelivery')->and($state->messages)->toBeEmpty();
});

test('clearing a promised date explains that the agreed deadline is preserved', function () {
    $due = today()->addDays(2)->toDateString();
    $tranche = $this->request->tranches()->create(['amount' => 150, 'status' => 'pending', 'due_date' => $due, 'promised_date' => today()->addDays(3)]);
    app(TrancheWorkflow::class)->update($this->finance, $this->request->id, $tranche->id, [
        'status' => 'pending', 'promised_date' => null, 'reschedule_reason' => 'Reviewing schedule',
    ]);
    $effect = DB::table('request_effects')->sole();
    $text = app(RequestEventMessage::class)->text($this->request, $effect->event, json_decode($effect->payload, true), 'ru');
    expect($tranche->fresh()->promised_date)->toBeNull()
        ->and($tranche->fresh()->due_date->toDateString())->toBe($due)
        ->and($text)->toContain('Обещанная дата оплаты снята', 'Согласованный срок остаётся прежним', 'Reviewing schedule');
});

test('unknown request states have a neutral localized label', function (string $lang, string $label) {
    expect(app(App\Services\TelegramRequestStatus::class)->label('future_state', $lang))->toBe($label);
})->with([['ru', 'Неизвестный статус'], ['en', 'Unknown status']]);
