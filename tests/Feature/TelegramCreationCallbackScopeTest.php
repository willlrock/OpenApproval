<?php

use App\Models\ApprovalRequest;
use App\Services\ManagementDocumentCreation;
use App\Services\RequestCreationNotifier;
use App\Telegram\Conversations\CreateApprovalRequest;
use App\Telegram\Conversations\CreateManagementDocument;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

class ScopedCreationTestConversation extends CreateApprovalRequest
{
    public string $scene = 'summary';

    public function start(Nutgram $bot, ?string $mode = null)
    {
        match ($this->scene) {
            'approvers' => $this->sendApproversKeyboard($bot),
            'quantity' => $this->askItemQtyForReview($bot),
            default => $this->showSummary($bot),
        };
    }

    private function askItemQtyForReview(Nutgram $bot): void
    {
        $this->sendConversationMessage($bot, 'Quantity?', reply_markup: $this->cancelButton($bot));
        $this->next('handleItemQty');
    }

    public function currentStep(): string
    {
        return $this->step;
    }

    public function legacyConfirmationState(): static
    {
        $this->step = 'handleConfirm';
        $this->creationCallbackToken = null;

        return $this;
    }
}

class ManagementConfirmationTestConversation extends CreateManagementDocument
{
    public function start(Nutgram $bot): void
    {
        $this->showSummary($bot);
    }
}

function pressCreationButton(FakeNutgram $bot, string $data, int $messageId = 123): void
{
    $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'data' => $data, 'message' => ['message_id' => $messageId, 'from' => [], 'date' => 1703892479],
    ])->run();
}

function freshCreationFixture(int $project, int $approver): ScopedCreationTestConversation
{
    $dialog = new ScopedCreationTestConversation;
    $dialog->projectId = $project;
    $dialog->currency = 'UZS';
    $dialog->transaction_type = 'bank';
    $dialog->supplier_name = 'Vendor';
    $dialog->approvers = [$approver];
    $dialog->items = [['name' => 'Cable', 'quantity' => 2, 'price_per_unit' => 10, 'total_price' => 20]];

    return $dialog;
}

function creationKeyboardCallbacks(FakeNutgram $bot): array
{
    $callbacks = [];
    foreach ($bot->getRequestHistory() as $entry) {
        $request = $entry['request'];
        if ($request->getUri()->getPath() !== 'sendMessage') {
            continue;
        }
        $data = FakeNutgram::getActualData($request, ['reply_markup' => []]);
        if (! empty($data['reply_markup']['inline_keyboard'])) {
            $callbacks = array_column(array_merge(...$data['reply_markup']['inline_keyboard']), 'callback_data');
        }
    }

    return $callbacks;
}

beforeEach(function () {
    seedRoles();
    $this->author = makeUserWithRole('requester');
    $this->approver = makeUserWithRole('approver');
    $this->project = makeProject();
    $this->author->projects()->attach($this->project);
    $this->approver->projects()->attach($this->project);
    $this->bot = FakeNutgram::instance();
    app()->instance(Nutgram::class, $this->bot);
    $user = new TelegramUser;
    $user->id = $this->author->telegram_id;
    $chat = new Chat;
    $chat->id = $user->id;
    $this->bot->setCommonUser($user)->setCommonChat($chat);
    // Load the actual routing, including the global cancel handler and fallback.
    (function (Nutgram $bot) {
        require base_path('routes/telegram.php');
    })($this->bot);
    $this->fixture = freshCreationFixture($this->project->id, $this->approver->id);
    $this->bot->onCommand('scope_review', function (Nutgram $bot) {
        ($this->fixture)($bot);
    });
});

test('an old confirmation cannot submit a new dialog after the ten minute duplicate guard expires', function () {
    $this->mock(RequestCreationNotifier::class)->shouldReceive('schedule')->andReturnNull();
    $this->bot->hearText('/scope_review')->run();
    $oldConfirm = creationKeyboardCallbacks($this->bot)[0];
    pressCreationButton($this->bot, $oldConfirm);
    expect(ApprovalRequest::count())->toBe(1);
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);

    $this->travel(11)->minutes();
    // A separate dialog has a fresh state, just like /approval in production.
    $this->fixture = freshCreationFixture($this->project->id, $this->approver->id);
    $this->fixture->supplier_name = 'New vendor';
    $this->fixture->items = [['name' => 'New item', 'quantity' => 3, 'price_per_unit' => 10, 'total_price' => 30]];
    $this->bot->hearText('/scope_review')->run();
    $newConfirm = creationKeyboardCallbacks($this->bot)[0];
    pressCreationButton($this->bot, $oldConfirm);

    expect(ApprovalRequest::count())->toBe(1);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);
    pressCreationButton($this->bot, $newConfirm, 456);
    expect(ApprovalRequest::count())->toBe(2)
        ->and((float) ApprovalRequest::latest('id')->first()->total_price)->toBe(30.0);
    $this->travel(11)->minutes();
    pressCreationButton($this->bot, $newConfirm, 456);
    expect(ApprovalRequest::count())->toBe(2);
});

test('old cancel buttons cannot terminate a new dialog but its current cancel works', function (bool $legacy) {
    $this->bot->hearText('/scope_review')->run();
    $oldCancel = $legacy ? 'global:cancel' : creationKeyboardCallbacks($this->bot)[1];
    $this->fixture = freshCreationFixture($this->project->id, $this->approver->id);
    $this->bot->hearText('/scope_review')->run();
    $currentCancel = creationKeyboardCallbacks($this->bot)[1];

    pressCreationButton($this->bot, $oldCancel);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);
    expect(ApprovalRequest::count())->toBe(0);

    pressCreationButton($this->bot, $currentCancel, 456);
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);
    expect(ApprovalRequest::count())->toBe(0);
})->with([false, true]);

test('unbound and malformed confirmations are rejected without consuming the current button', function (string $data) {
    $this->mock(RequestCreationNotifier::class)->shouldReceive('schedule')->once();
    $this->bot->hearText('/scope_review')->run();
    $confirm = creationKeyboardCallbacks($this->bot)[0];
    pressCreationButton($this->bot, $data);
    expect(ApprovalRequest::count())->toBe(0);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);
    pressCreationButton($this->bot, $confirm);
    expect(ApprovalRequest::count())->toBe(1);
})->with(['confirm:yes', 'cr:', 'cr:wrong:confirm:yes']);

test('an old approver keyboard cannot choose an approver in a different dialog or advance a different step', function (string $role) {
    $this->approver->update(['role_id' => \App\Models\Role::where('name', $role)->value('id')]);
    $this->fixture->scene = 'approvers';
    $this->fixture->approvers = [];
    $this->bot->hearText('/scope_review')->run();
    $oldChoose = creationKeyboardCallbacks($this->bot)[0];

    $this->fixture = freshCreationFixture($this->project->id, $this->approver->id);
    $this->fixture->scene = 'approvers';
    $this->fixture->approvers = [];
    $this->bot->hearText('/scope_review')->run();
    $currentChoose = creationKeyboardCallbacks($this->bot)[0];
    pressCreationButton($this->bot, $oldChoose);
    $saved = $this->bot->currentConversation($this->author->telegram_id, $this->author->telegram_id, null);
    expect($saved->approvers)->toBe([])->and($saved->currentStep())->toBe('handleApprover');

    pressCreationButton($this->bot, $currentChoose, 456);
    $done = creationKeyboardCallbacks($this->bot)[0];
    // Redrawing the same step also invalidates its previous keyboard.
    pressCreationButton($this->bot, $currentChoose, 456);
    $saved = $this->bot->currentConversation($this->author->telegram_id, $this->author->telegram_id, null);
    expect($saved->approvers)->toBe([$this->approver->id]);
    pressCreationButton($this->bot, $done, 457);
    $saved = $this->bot->currentConversation($this->author->telegram_id, $this->author->telegram_id, null);
    expect($saved->currentStep())->toBe('handleAttachment');
    pressCreationButton($this->bot, $done, 457);
    $saved = $this->bot->currentConversation($this->author->telegram_id, $this->author->telegram_id, null);
    expect($saved->currentStep())->toBe('handleAttachment')->and(ApprovalRequest::count())->toBe(0);
})->with(['approver', 'treasurer']);

test('validation without a replacement keyboard leaves the current cancel button usable', function () {
    $this->fixture->scene = 'quantity';
    $this->bot->hearText('/scope_review')->run();
    $cancel = creationKeyboardCallbacks($this->bot)[0];
    $this->bot->hearText('not a quantity')->run();
    pressCreationButton($this->bot, $cancel);
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);
    expect(ApprovalRequest::count())->toBe(0);
});

test('pre-deployment cached dialogs reject legacy buttons and can be restarted through the menu', function () {
    $this->bot->stepConversation($this->fixture->legacyConfirmationState(), $this->author->telegram_id, $this->author->telegram_id);
    pressCreationButton($this->bot, 'confirm:yes');
    expect(ApprovalRequest::count())->toBe(0);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);
    $this->bot->hearText('/approval')->run();
    $projectButton = creationKeyboardCallbacks($this->bot)[0];
    expect($projectButton)->toStartWith('cr:');
    pressCreationButton($this->bot, $projectButton);
    $saved = $this->bot->currentConversation($this->author->telegram_id, $this->author->telegram_id, null);
    expect($saved->projectId)->toBe($this->project->id)->and(ApprovalRequest::count())->toBe(0);
});

test('a current bound confirmation still rechecks revoked access', function (string $access) {
    $this->bot->hearText('/scope_review')->run();
    $confirm = creationKeyboardCallbacks($this->bot)[0];
    match ($access) {
        'project' => $this->author->projects()->detach($this->project),
        'approver' => $this->approver->projects()->detach($this->project),
        'account' => $this->author->update(['account_status' => 'pending']),
    };
    pressCreationButton($this->bot, $confirm);
    expect(ApprovalRequest::count())->toBe(0);
})->with(['project', 'approver', 'account']);

test('creation callbacks remain within Telegram size limits and the PDF creation dialog uses the same protection', function () {
    $this->bot->hearText('/approvalpdf')->run();
    $oldCancel = creationKeyboardCallbacks($this->bot)[0];
    $this->bot->hearText('/approvalpdf')->run();
    $currentCancel = creationKeyboardCallbacks($this->bot)[0];
    expect($currentCancel)->not->toBe($oldCancel)->and(strlen($currentCancel))->toBeLessThanOrEqual(64);
    pressCreationButton($this->bot, $oldCancel);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);
    pressCreationButton($this->bot, $currentCancel, 456);
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);
});

test('an older management summary cannot confirm the active document', function () {
    $submissions = [];
    $this->mock(ManagementDocumentCreation::class)->shouldReceive('createFrozen')
        ->andReturnUsing(function ($actor, $input) use (&$submissions) {
            $submissions[] = $input['title'];

            return new ApprovalRequest(['id' => 1]);
        });
    $title = 'First order';
    $this->bot->onCommand('management_scope_review', function (Nutgram $bot) use (&$title) {
        $dialog = new ManagementConfirmationTestConversation;
        $dialog->title = $title;
        $dialog->documentKind = 'order';
        $dialog->effectiveDateMode = 'approval_date';
        $dialog->projectId = $this->project->id;
        $dialog($bot);
    });
    $this->bot->hearText('/management_scope_review')->run();
    $oldConfirm = creationKeyboardCallbacks($this->bot)[0];
    $title = 'Second order';
    $this->bot->hearText('/management_scope_review')->run();
    $currentConfirm = creationKeyboardCallbacks($this->bot)[0];

    pressCreationButton($this->bot, $oldConfirm);
    pressCreationButton($this->bot, 'md_create:confirm');
    expect($submissions)->toBeEmpty();
    expect(strlen($currentConfirm))->toBeLessThanOrEqual(64);
    $this->bot->assertActiveConversation($this->author->telegram_id, $this->author->telegram_id);

    pressCreationButton($this->bot, $currentConfirm, 456);
    expect($submissions)->toBe(['Second order']);
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);
});

test('a new Telegram account cannot open the expense wizard before registration', function () {
    $this->author->update(['account_status' => 'new']);

    $this->bot->hearText('/approval')->run();

    expect(creationKeyboardCallbacks($this->bot))->toBeEmpty();
    $this->bot->assertNoConversation($this->author->telegram_id, $this->author->telegram_id);
});
