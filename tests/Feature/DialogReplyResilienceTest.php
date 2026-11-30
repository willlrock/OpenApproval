<?php

use App\Jobs\SendTelegramReply;
use App\Models\ApprovalRequest;
use App\Services\TelegramReplies;
use App\Telegram\Conversations\CreateManagementDocument;
use App\Telegram\Conversations\MyRequests;
use App\Telegram\Conversations\RegisterUser;
use App\Telegram\Conversations\RejectRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Bus;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Telegram\Types\Media\Document;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/** Opens a saved dialog at a step, as Nutgram does after reading it from the cache. */
trait OpensDialogAtStep
{
    public function at(string $step, array $state = []): static
    {
        $this->step = $step;
        foreach ($state as $property => $value) {
            $this->{$property} = $value;
        }

        return $this;
    }

    public function savedStep(): ?string
    {
        return $this->step;
    }
}

class ResilientRejectDialog extends RejectRequest
{
    use OpensDialogAtStep;
}

class ResilientDocumentDialog extends CreateManagementDocument
{
    use OpensDialogAtStep;
}

class ResilientRegistrationDialog extends RegisterUser
{
    use OpensDialogAtStep;
}

class ResilientRequestsDialog extends MyRequests
{
    use OpensDialogAtStep;
}

class ResilientConvertSupplyDialog extends \App\Telegram\Conversations\ConvertSupplyRequest
{
    use OpensDialogAtStep;
}

function dialogReplyTimeout(): ConnectException
{
    return new ConnectException('private message and bot token', new Request('POST', 'https://api.telegram.org/botPRIVATE/sendMessage'), null, ['errno' => 28]);
}

beforeEach(function () {
    seedRoles();
    Bus::fake();
    $this->author = makeUserWithRole('requester');
    $this->approver = makeUserWithRole('approver');
    $this->project = makeProject();
    $this->author->projects()->attach($this->project);
    $this->approver->projects()->attach($this->project);
    $this->events = [];
    $this->bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $this->bot);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($this->author->telegram_id)->byDefault();
    $this->bot->shouldReceive('messageThreadId')->andReturnNull();
    $this->bot->shouldReceive('update')->andReturnNull();
    $this->bot->shouldReceive('isCallbackQuery')->andReturnFalse()->byDefault();
    $this->bot->shouldReceive('stepConversation')->andReturnUsing(function ($conversation) {
        $this->events[] = 'saved:'.$conversation->savedStep();

        return $this->bot;
    })->byDefault();
    $this->bot->shouldReceive('endConversation')->andReturnUsing(function () {
        $this->events[] = 'ended';

        return $this->bot;
    });
    $this->message = new Message;
    $this->bot->shouldReceive('message')->andReturn($this->message);
});

function recordDialogReplies(object $test, ?callable $fail = null): void
{
    $test->bot->shouldReceive('sendMessage')->andReturnUsing(function (...$parameters) use ($test, $fail) {
        $text = $parameters['text'] ?? $parameters[0];
        if ($fail && $fail($text)) {
            throw dialogReplyTimeout();
        }
        $test->events[] = 'message:'.$text;
    });
}

test('a converted dialog commits and ends before its reply, and a timed-out reply is queued', function () {
    $request = ApprovalRequest::create(['applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'pending_approval', 'name' => 'Cable', 'currency' => 'UZS', 'total_price' => 20, 'expected_approval_level' => 1]);
    $request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'pending']);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($this->approver->telegram_id);
    $this->message->text = 'Wrong supplier';
    $this->bot->shouldReceive('sendMessage')->once()->andReturnUsing(function () use ($request) {
        expect($this->events)->toBe(['ended'])->and($request->fresh()->status)->toBe('rejected');
        throw dialogReplyTimeout();
    });

    (new ResilientRejectDialog)->at('handleComment', ['requestId' => $request->id, 'revision' => $request->fresh()->revision])($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, fn ($job) => $job->parameters['text'] === __('bot.request_rejected', [], 'ru')
        && $job->parameters['chat_id'] === $this->approver->telegram_id);
});

test('the template file arrives before its upload prompt and the next step is saved first', function () {
    expect(is_file(config('management_documents.template_paths.order')))->toBeTrue();
    $callback = new CallbackQuery;
    $callback->data = 'md_effective:approval_date';
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andReturnUsing(function () {
        $this->events[] = 'ack';
    });
    $this->bot->shouldReceive('sendDocument')->once()->andReturnUsing(function () {
        $this->events[] = 'document';
    });
    recordDialogReplies($this);

    (new ResilientDocumentDialog)->at('handleEffectiveDateMode', ['documentKind' => 'order'])($this->bot);

    expect($this->events)->toBe(['ack', 'document', 'saved:handleUpload', 'message:'.__('bot.md_upload_prompt', [], 'ru')]);
});

test('the processing reply is delivered before the slow document conversion starts', function () {
    $document = new Document;
    $document->file_id = 'file-1';
    $document->file_name = 'Order.docx';
    $document->file_size = 123;
    $this->message->document = $document;
    $sentBeforeConversion = null;
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->once()->andReturnUsing(function () use (&$sentBeforeConversion) {
        // The dialog catches every conversion error, so record instead of asserting here.
        $sentBeforeConversion = $this->events;
        throw new RuntimeException('Conversion unavailable');
    });
    recordDialogReplies($this);

    (new ResilientDocumentDialog)->at('handleUpload', ['documentKind' => 'order'])($this->bot);

    expect($sentBeforeConversion)->toBe(['message:'.__('bot.md_processing', [], 'ru')])
        ->and($this->events)->toBe([
            'message:'.__('bot.md_processing', [], 'ru'),
            'message:'.__('bot.md_conversion_failed', [], 'ru'),
        ]);
});

test('a timed-out processing reply is queued and the conversion still runs', function () {
    $document = new Document;
    $document->file_id = 'file-1';
    $document->file_name = 'Order.docx';
    $document->file_size = 123;
    $this->message->document = $document;
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->once()->andThrow(new RuntimeException('Conversion unavailable'));
    recordDialogReplies($this, fn ($text) => $text === __('bot.md_processing', [], 'ru'));

    (new ResilientDocumentDialog)->at('handleUpload', ['documentKind' => 'order'])($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, fn ($job) => $job->parameters['text'] === __('bot.md_processing', [], 'ru'));
    expect($this->events)->toBe(['message:'.__('bot.md_conversion_failed', [], 'ru')]);
});

test('registration keeps its own callback guard and queues a reply that timed out', function () {
    recordDialogReplies($this, fn () => true);
    $this->message->text = 'not a photo';

    (new ResilientRegistrationDialog)->at('handleSignature')($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, fn ($job) => $job->parameters['text'] === __('bot.reg_send_photo', [], 'ru'));

    $callback = new CallbackQuery;
    $callback->data = 'reg:confirm:old';
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery')->once()
        ->withArgs(fn (...$args) => in_array(__('bot.reg_review_expired', [], 'ru'), $args, true))->andThrow(new TelegramException(
            'Bad Request: query is too old and response timeout expired or query ID is invalid', 400,
        ));

    expect((new ResilientRegistrationDialog)->at('handleFullName')($this->bot))->toBeNull();
    Bus::assertDispatchedTimes(SendTelegramReply::class, 1);
});

test('a paused-route notice that timed out is queued together with the card, in order', function () {
    $request = ApprovalRequest::create(['applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'approval_paused', 'name' => 'Cable', 'currency' => 'UZS', 'total_price' => 20, 'expected_approval_level' => 1]);
    $callback = new CallbackQuery;
    $callback->data = 'detail:'.$request->id;
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andReturnNull();
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(dialogReplyTimeout());

    (new ResilientRequestsDialog)->at('handleDetail')($this->bot);

    expect($this->events)->toBe(['ended']);
    Bus::assertDispatched(SendTelegramReply::class, function ($job) use ($request) {
        $jobs = [$job, ...array_map('unserialize', $job->chained)];
        expect($jobs)->toHaveCount(2)
            ->and($jobs[0]->parameters['reply_markup']->inline_keyboard[0][0]->url)->toBe(route('requests.detail', $request->id))
            ->and($jobs[1]->parameters['text'])->toContain('#'.$request->id);

        return true;
    });
});

test('a supplier name typed before the suggestions survives into the next update', function () {
    $director = makeUserWithRole('supplier');
    $director->projects()->attach($this->project);
    $request = ApprovalRequest::create(['applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'supply', 'status' => 'pending_supply', 'name' => 'Cable']);
    \App\Models\Supplier::create(['name' => 'Vendor Trade', 'inn' => '001234567', 'is_active' => true]);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($director->telegram_id);
    $saved = null;
    $this->bot->shouldReceive('stepConversation')->andReturnUsing(function ($conversation) use (&$saved) {
        // As Nutgram's cache does: the next update gets only what next() stored.
        $saved = serialize($conversation);
        $this->events[] = 'saved:'.$conversation->savedStep();

        return $this->bot;
    });
    recordDialogReplies($this);
    $this->message->text = 'Vendor';
    (new ResilientConvertSupplyDialog)->at('handleSupplier', [
        'requestId' => $request->id, 'revision' => $request->fresh()->revision, 'currency' => 'USD',
    ])($this->bot);

    expect($this->events)->toBe(['saved:handleSupplier', 'message:'.__('bot.conv_supplier_search', ['text' => 'Vendor'], 'ru')]);

    $callback = new CallbackQuery;
    $callback->data = 'sup:new';
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andReturnNull();
    $next = unserialize($saved);
    $next($this->bot);

    $next = unserialize($saved);
    expect($next->savedStep())->toBe('handleDeadline')
        ->and($next->supplierName)->toBe('Vendor')
        ->and($next->supplierId)->toBeNull()
        ->and(end($this->events))->toBe('message:'.__('bot.conv_deadline_prompt', [], 'ru'));
});

test('flushing outside a dialog invocation delivers nothing', function () {
    $this->bot->shouldNotReceive('sendMessage');

    app(TelegramReplies::class)->flush($this->bot);

    Bus::assertNothingDispatched();
});
