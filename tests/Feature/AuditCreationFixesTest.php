<?php

use App\Jobs\SendTelegramReply;
use App\Models\ApprovalRequest;
use App\Models\Supplier;
use App\Services\ApprovalRequestCreation;
use App\Services\PdfImport\ParsedPaymentRequest;
use App\Services\TelegramHtmlMessage;
use App\Telegram\Conversations\CreateApprovalRequest;
use App\Telegram\Conversations\CreateSupplyRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

class AuditCreationExpense extends CreateApprovalRequest
{
    public function summary(Nutgram $bot): void
    {
        $this->showSummary($bot);
    }

    public function analyze(array $analysis): ?string
    {
        return $this->applyPdfAnalysis($analysis, 'audit-pdf-file');
    }

    protected function next(string $step, mixed $type = null): static
    {
        return $this;
    }
}

class AuditCreationSupply extends CreateSupplyRequest
{
    public function atConfirmation(?string $scope = null): static
    {
        $this->step = 'handleConfirm';
        $this->creationCallbackToken = $scope;
        $this->creationDialogClosed = false;

        return $this;
    }

    public function summary(Nutgram $bot): void
    {
        $this->showSummary($bot);
    }

    protected function next(string $step, mixed $type = null): static
    {
        return $this;
    }
}

beforeEach(function () {
    seedRoles();
    $this->author = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('supplier');
    $this->project = makeProject('Creation regression project');
    $this->author->projects()->attach($this->project);
    $this->signer->projects()->attach($this->project);
    $this->input = [
        'type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'USD',
        'transaction_type' => 'bank', 'supplier_name' => 'Proposed supplier',
        'items' => [['name' => 'Goods', 'quantity' => 2, 'price_per_unit' => 10]],
        'approvers' => [$this->signer->id],
    ];
});

test('PDF analysis and cancellation do not write the shared supplier directory', function (bool $existing) {
    $supplier = $existing ? Supplier::create(['name' => 'Extracted supplier', 'inn' => null]) : null;
    $before = Supplier::count();
    $dialog = new AuditCreationExpense;
    $parsed = new ParsedPaymentRequest('Invoice', 'Audit1', null, 100, 100, 'UZS', null, [], [], [], []);
    $issue = $dialog->analyze(['parsed' => $parsed, 'match' => [
        'project' => $this->project, 'supplier_party' => ['name' => 'Extracted supplier', 'inn' => '999999999'],
    ]]);
    expect($issue)->toBe($existing ? 'bot.supplier_identity_conflict' : null)
        ->and(Supplier::count())->toBe($before)
        ->and($dialog->supplier_id)->toBeNull()
        ->and(ApprovalRequest::count())->toBe(0);
    if ($supplier) {
        expect($supplier->fresh()->inn)->toBeNull();
    } else {
        expect($dialog->supplier_name)->toBe('Extracted supplier')->and($dialog->supplier_inn)->toBe('999999999');
        $request = app(ApprovalRequestCreation::class)->create($this->author, $this->input + [], notify: false);
        expect($request->supplier_name)->toBe('Proposed supplier')->and(Supplier::count())->toBe($before);
    }
})->with([true, false]);

test('a durable creation key survives cache expiry and changed input without repeating business writes', function (string $type) {
    $input = $type === 'supply' ? ['type' => 'supply', 'project_id' => $this->project->id,
        'deadline_date' => today()->toDateString(), 'items' => [['name' => 'Goods', 'quantity' => 2]]] : $this->input;
    $key = (string) Str::uuid();
    $first = app(ApprovalRequestCreation::class)->create($this->author, $input, submissionKey: $key);
    $this->travel(11)->minutes();
    $input['items'][0]['name'] = 'A stale dialog must not overwrite committed content';
    $retry = app(ApprovalRequestCreation::class)->create($this->author, $input, submissionKey: $key);
    expect($retry->id)->toBe($first->id)->and(ApprovalRequest::count())->toBe(1)
        ->and($retry->items->first()->name)->toBe('Goods')
        ->and(DB::table('request_creation_notifications')->count())->toBe(1);
    $separate = app(ApprovalRequestCreation::class)->create($this->author, $input, submissionKey: (string) Str::uuid());
    expect($separate->id)->not->toBe($first->id)->and(ApprovalRequest::count())->toBe(2);
})->with(['approval', 'supply']);

test('creation keys reject invalid identities foreign owners other types and deleted results', function () {
    $service = app(ApprovalRequestCreation::class);
    expect(fn () => $service->create($this->author, $this->input, submissionKey: 'not-a-uuid'))
        ->toThrow(Illuminate\Validation\ValidationException::class);
    $key = (string) Str::uuid();
    $first = $service->create($this->author, $this->input, notify: false, submissionKey: $key);
    $other = makeUserWithRole('requester');
    expect(fn () => $service->create($other, $this->input, notify: false, submissionKey: $key))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(fn () => $service->create($this->author, ['type' => 'supply'], submissionKey: $key))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    $first->delete();
    expect(fn () => $service->create($this->author, $this->input, submissionKey: $key))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(ApprovalRequest::withTrashed()->count())->toBe(1);
});

test('a new scoped supply dialog rejects a raw callback and a legacy confirmation remains idempotent after reply timeout', function () {
    Bus::fake();
    $bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $bot);
    $bot->shouldReceive('userId', 'chatId')->andReturn($this->author->telegram_id);
    $bot->shouldReceive('messageThreadId', 'update')->andReturnNull();
    $bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $callback = new CallbackQuery;
    $callback->data = 'confirm:yes';
    $callback->message = new Message;
    $callback->message->message_id = 701;
    $bot->shouldReceive('callbackQuery')->andReturn($callback);
    $bot->shouldReceive('answerCallbackQuery', 'editMessageReplyMarkup')->andReturnNull();
    $ended = false;
    $bot->shouldReceive('endConversation')->andReturnUsing(function () use (&$ended, $bot) {
        $ended = true;

        return $bot;
    });
    $bot->shouldReceive('sendMessage')->andReturnUsing(function () use (&$ended) {
        expect($ended)->toBeTrue();
        throw new ConnectException('Synthetic timeout', new Request('POST', 'https://example.invalid/sendMessage'));
    });
    $new = (new AuditCreationSupply)->atConfirmation('already-scoped');
    $new($bot);
    expect(ApprovalRequest::count())->toBe(0);

    $legacy = (new AuditCreationSupply)->atConfirmation();
    $legacy->projectId = $this->project->id;
    $legacy->deadlineDate = today()->toDateString();
    $legacy->items = [['name' => 'Goods', 'quantity' => 2]];
    $saved = unserialize(serialize($legacy));
    $legacy($bot);
    expect($ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(1);
    Bus::assertDispatched(SendTelegramReply::class);
    $this->travel(11)->minutes();
    $saved($bot);
    expect(ApprovalRequest::count())->toBe(1)->and(DB::table('request_creation_notifications')->count())->toBe(1);
    $callback->message->message_id = 702;
    $separate = unserialize(serialize($saved));
    $separate->submissionKey = null;
    $separate->atConfirmation();
    $separate($bot);
    expect(ApprovalRequest::count())->toBe(2);
});

test('legal long summaries retain complete text valid markup and one final confirmation keyboard', function () {
    foreach ([new AuditCreationExpense, new AuditCreationSupply] as $dialog) {
        $messages = [];
        $bot = Mockery::mock(Nutgram::class);
        $bot->shouldReceive('userId')->andReturn($this->author->telegram_id);
        $bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, ...$options) use (&$messages) {
            $messages[] = ['text' => $text, 'keyboard' => collect($options)->first(fn ($option) => $option instanceof SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup)];
        });
        $dialog->projectId = $this->project->id;
        $dialog->deadlineDate = today()->toDateString();
        $description = str_repeat('😀 & <quoted> ', 150);
        $dialog->items = array_map(fn ($n) => ['name' => 'Item '.$n, 'description' => $description,
            'quantity' => 1, 'price_per_unit' => 1, 'total_price' => 1], range(1, 3));
        if ($dialog instanceof AuditCreationExpense) {
            $dialog->currency = 'USD';
            $dialog->transaction_type = 'bank';
            $dialog->supplier_name = 'Vendor & Co';
            $dialog->approvers = [$this->signer->id];
        }
        $dialog->summary($bot);
        expect(count($messages))->toBeGreaterThan(1);
        $visible = '';
        foreach ($messages as $index => $message) {
            expect(strlen(mb_convert_encoding($message['text'], 'UTF-16LE', 'UTF-8')) / 2)->toBeLessThanOrEqual(2000);
            $visible .= html_entity_decode(strip_tags($message['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            expect($message['keyboard'] !== null)->toBe($index === array_key_last($messages));
            $dom = new DOMDocument;
            expect(@$dom->loadHTML('<?xml encoding="UTF-8">'.$message['text']))->toBeTrue();
        }
        expect(substr_count($visible, $description))->toBe(3)->and($visible)->toContain('<quoted>');
    }
});

test('HTML pagination rejects malformed markup and keeps entities and nested formatting intact', function () {
    $service = new TelegramHtmlMessage;
    $content = '<b>Header</b>\n<i>'.htmlspecialchars(str_repeat('😀 < & > ', 700), ENT_QUOTES, 'UTF-8').'</i>';
    $pages = $service->pages($content);
    expect(count($pages))->toBeGreaterThan(1)
        ->and(implode('', array_map(fn ($page) => html_entity_decode(strip_tags($page), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $pages)))
        ->toBe(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    foreach (['<b>missing close', '<i></b>', '<script>bad</script>', 'raw & text'] as $bad) {
        expect(fn () => $service->pages($bad))->toThrow(InvalidArgumentException::class);
    }
});
