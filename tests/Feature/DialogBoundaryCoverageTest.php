<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject();
    $this->owner->projects()->attach($this->project);
});

it('keeps the supply draft on invalid typed inputs', function (string $method, string $text) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('create_supply');
    $dialog->projectId = $this->project->id;
    dialogInput($dialog, $bot, $state, $method, $text);
    expect($dialog->items)->toBeEmpty()->and($state->messages)->not->toBeEmpty()->and($dialog->ended)->toBeFalse();
})->with([['handleProject', 'typed'], ['handleItemName', ''], ['handleItemQty', 'bad'], ['handleExcelUpload', 'no document'], ['handleDeadline', '01.01.2000'], ['handleSummaryAction', 'typed'], ['handleAttachment', 'not a file']]);

it('refuses to save a supply draft after project access was withdrawn', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('create_supply');
    $dialog->projectId = $this->project->id;
    $dialog->items = [['name' => 'Item', 'quantity' => 1, 'description' => '']];
    $dialog->deadlineDate = today()->addDay()->toDateString();
    $this->owner->projects()->detach();
    dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    expect(ApprovalRequest::count())->toBe(0)->and($dialog->ended)->toBeTrue();
});

it('allows an administrator to submit a supply draft to an active project', function () {
    $admin = makeUserWithRole('superadmin');
    $signer = makeUserWithRole('approver');
    $director = makeUserWithRole('supplier');
    foreach ([$signer, $director] as $u) {
        $u->projects()->attach($this->project);
    }
    [$bot,$state] = flowBot($admin);
    $dialog = flowDialog('create_supply');
    $dialog->projectId = $this->project->id;
    $dialog->items = [['name' => 'Item', 'quantity' => 1, 'description' => '']];
    $dialog->deadlineDate = today()->addDay()->toDateString();
    dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    expect(ApprovalRequest::sole()->applicant_id)->toBe($admin->id);
});

it('returns to the project picker when resuming a rejected expense', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('expense');
    $dialog->editRequestId = 999;
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleProject');
});

it('cancels PDF and spreadsheet uploads before reading their contents', function (string $method) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('expense');
    dialogInput($dialog, $bot, $state, $method, '/cancel');
    expect($dialog->ended)->toBeTrue();
})->with(['handlePdfUpload', 'handleExcelUpload']);

it('shows the statistics button reminder for a typed answer', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('stats');
    dialogInput($dialog, $bot, $state, 'handleChoice', 'typed');
    expect($state->messages)->not->toBeEmpty()->and($dialog->ended)->toBeFalse();
});

it('rechecks finance authorization when an account is revoked between callbacks', function (string $entry) {
    $actor = makeUserWithRole('treasurer');
    [$bot,$state] = flowBot($actor);
    $dialog = new class extends \App\Telegram\Conversations\FinancePanel
    {
        use RecordsDialogState;

        public function showPending(Nutgram $bot)
        {
            $this->showPendingRequests($bot);
        }

        public function showPaid(Nutgram $bot)
        {
            $this->showPaidRequests($bot);
        }
    };
    $actor->update(['is_active' => false]);
    $state->callback = 'fin:pending';
    $dialog->$entry($bot);
    expect($dialog->ended)->toBeTrue();
})->with(['start', 'handleMainChoice', 'handleRequestChoice', 'handlePaidChoice', 'showPending', 'showPaid']);

it('opens the finance pending view through its initial filter', function () {
    [$bot,$state] = flowBot(makeUserWithRole('treasurer'));
    $dialog = flowDialog('finance');
    $dialog->start($bot, 'pending');
    expect($dialog->recordedStep)->toBe('handleMainChoice');
});

it('ignores typed finance answers while awaiting keyboard callbacks', function (string $entry) {
    [$bot,$state] = flowBot(makeUserWithRole('treasurer'));
    $dialog = flowDialog('finance');
    dialogInput($dialog, $bot, $state, $entry, 'typed');
    expect($state->messages)->toBeEmpty();
})->with(['handleMainChoice', 'handleRequestChoice', 'handlePaidChoice']);

it('rechecks the pending supply before each sensitive conversion step', function (string $entry) {
    $actor = makeUserWithRole('supplier');
    $actor->projects()->attach($this->project);
    [$bot,$state] = flowBot($actor);
    $dialog = new class extends \App\Telegram\Conversations\ConvertSupplyRequest
    {
        use RecordsDialogState;

        public function askPrice(Nutgram $b)
        {
            $this->askPrices($b);
        }

        public function approversList(Nutgram $b)
        {
            $this->sendApproversKeyboard($b);
        }

        public function finishConversion(Nutgram $b)
        {
            $this->convert($b);
        }
    };
    $dialog->requestId = 999;
    $dialog->totalTranches = 1;
    $dialog->currentTrancheVal = 10;
    $dialog->currentTrancheDate = today()->toDateString();
    $state->text = '10';
    $state->callback = $entry === 'handleApprover' ? 'apr:1' : null;
    $dialog->$entry($bot);
    expect($dialog->ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(0);
})->with(['handleNewQty', 'askPrice', 'handleSupplier', 'handleTrancheAmount', 'handleTrancheComment', 'approversList', 'finishConversion', 'handleApprover']);

it('handles stale or empty decision conversations without applying a decision', function (string $kind, string $step, string $text, ?string $callback) {
    require_once app_path('Helpers/telegram.php');
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog($kind);
    $dialog->requestId = 999;
    if ($step === 'start') {
        $dialog->start($bot);
    } else {
        dialogInput($dialog, $bot, $state, $step, $text, $callback);
    }
    expect(ApprovalRequest::count())->toBe(0);
    if ($kind === 'reject' || $step === 'start' || $text === '/cancel') {
        expect($dialog->ended)->toBeTrue();
    }
})->with([
    ['comment', 'start', '', null], ['comment', 'handleComment', '', null], ['comment', 'handleComment', '', 'unknown'], ['comment', 'handleComment', '/cancel', null],
    ['reject', 'handleComment', '/cancel', null], ['cancel_supply', 'start', '', null], ['cancel_supply', 'handleReason', '', null], ['cancel_supply', 'handleReason', '/cancel', null],
]);

it('does not start rejection for an unlinked Telegram account', function () {
    [$bot,$state] = flowBot($this->owner);
    $this->owner->update(['telegram_id' => null]);
    $dialog = flowDialog('reject');
    $dialog->start($bot, 999);
    expect($dialog->ended)->toBeTrue()->and($state->messages)->not->toBeEmpty();
});

it('uses localized BotLang translation entrypoints', function () {
    [$bot,$state] = flowBot($this->owner);
    expect(\App\Helpers\BotLang::t($bot, 'bot.adm_back_btn'))->toBe(__('bot.adm_back_btn', [], 'ru'))->and(\App\Helpers\BotLang::tl('en', 'bot.adm_back_btn'))->toBe(__('bot.adm_back_btn', [], 'en'));
});

it('paginates a long request description and displays an approved protocol hint', function () {
    $request = ApprovalRequest::create(['name' => 'Long description', 'description' => str_repeat('Длинное описание ', 400), 'type' => 'approval', 'status' => 'approved', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'pdf_url' => 'protocols/file.pdf']);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('requests');
    dialogInput($dialog, $bot, $state, 'handleDetail', callback: 'detail:'.$request->id);
    expect(count($state->messages))->toBeGreaterThan(2)->and($dialog->ended)->toBeTrue();
});

it('does not apply typed route recovery input as a callback', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('recover');
    dialogInput($dialog, $bot, $state, 'handle', 'typed');
    expect($state->messages)->toBeEmpty();
});
it('keeps failed finance exports cleaned when store or stream creation fails', function (bool $storeFails) {
    $actor = makeUserWithRole('treasurer');
    [$bot,$state] = flowBot($actor);
    $dialog = flowDialog('finance');
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->andReturnTrue();
    if (! $storeFails) {
        $disk->shouldReceive('readStream')->once()->andReturnFalse();
    }Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    \Maatwebsite\Excel\Facades\Excel::shouldReceive('store')->once()->andReturn(! $storeFails);
    expect(fn () => dialogInput($dialog, $bot, $state, 'handleMainChoice', callback: 'fin:export'))->toThrow(RuntimeException::class, $storeFails ? 'store the finance export' : 'read the finance export');
    expect($state->documents)->toBeEmpty();
})->with([true, false]);
it('keeps approval without comment retryable when keyboard acknowledgement and removal fail', function () {
    require_once app_path('Helpers/telegram.php');
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('comment');
    $dialog->requestId = 999;
    $bot->shouldReceive('answerCallbackQuery', 'editMessageReplyMarkup')->once()->andThrow(new RuntimeException('Transport unavailable'));
    dialogInput($dialog, $bot, $state, 'handleComment', callback: 'global:cancel');
    expect($dialog->ended)->toBeTrue();
});
it('retains a pending registration when another account claims the phone before confirmation', function () {
    $this->owner->update(['account_status' => 'new']);
    makeUserWithRole('requester', ['phone' => '+998900004411']);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('registration');
    $dialog->phone = '998900004411';
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'reg:confirm');
    expect($this->owner->fresh()->account_status)->toBe('new')->and($dialog->recordedStep)->toBeNull()->and(collect($state->messages)->pluck('text')->implode(' '))->toContain('Этот номер уже используется');
    expect(\App\Telegram\Conversations\RegisterUser::getProjects())->toBe([$this->project->id => $this->project->name]);
});
