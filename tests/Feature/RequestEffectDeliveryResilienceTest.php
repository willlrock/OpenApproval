<?php

use App\Exceptions\RequestEffectDeliveryDeferred;
use App\Jobs\DeliverRequestEffect;
use App\Models\ApprovalRequest;
use App\Services\PdfGeneratorService;
use App\Services\RequestEffects;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

beforeEach(function () {
    seedRoles();
    $this->messages = fakeBot();
    Storage::fake('local');
    config(['google_sheets.spreadsheet_id' => null]);
    $this->author = makeUserWithRole('requester');
    $this->approver = makeUserWithRole('approver');
    $this->request = ApprovalRequest::create([
        'applicant_id' => $this->author->id, 'project_id' => makeProject()->id,
        'type' => 'approval', 'status' => 'paid', 'currency' => 'UZS',
        'name' => 'Delivery regression', 'total_price' => 100,
    ]);
    $this->request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'approved']);
    $this->author->projects()->attach($this->request->project_id);
    $this->approver->projects()->attach($this->request->project_id);
    $this->pdfGenerator = $this->mock(PdfGeneratorService::class);
    $this->pdfGenerator->shouldReceive('generateProtocol')->andReturnUsing(function ($request) {
        Storage::disk('local')->put('protocols/test.pdf', '%PDF-test-content');
        $request->update(['pdf_url' => 'protocols/test.pdf']);

        return 'protocols/test.pdf';
    });
    $this->effects = new class extends RequestEffects
    {
        public float $clock = 0;

        protected function monotonicSeconds(): float
        {
            return $this->clock;
        }
    };
    $this->effects->record($this->request, 'paid');
    $this->effectId = DB::table('request_effects')->value('id');
});

test('PDF transport failures retry only the unfinished recipient with a fresh upload stream', function () {
    $attempts = [];
    app(Nutgram::class)->shouldReceive('sendDocument')->times(3)->andReturnUsing(function (...$args) use (&$attempts) {
        $recipient = $args[1];
        $attempts[] = $recipient;
        expect($args[0]->getResource()->getContents())->toBe('%PDF-test-content')
            ->and($args[array_key_last($args)])->toBe(['timeout' => 30, 'connect_timeout' => 10]);
        if (count($attempts) === 1) {
            throw new ConnectException('secret bot credentials', new Request('POST', 'https://api.telegram.org/botSECRET/sendDocument'));
        }
    });
    try {
        $this->effects->deliver($this->effectId);
        test()->fail('The incomplete delivery must remain pending.');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toContain('pdf:'.$this->author->id)->not->toContain('SECRET', 'credentials');
    }
    expect(DB::table('request_effects')->value('completed_at'))->toBeNull();
    $this->effects->deliver($this->effectId);
    $this->effects->deliver($this->effectId);

    expect($attempts)->toBe([$this->author->telegram_id, $this->approver->telegram_id, $this->author->telegram_id])
        ->and(count($this->messages->messagesTo($this->author->telegram_id)))->toBe(1)
        ->and(count($this->messages->messagesTo($this->approver->telegram_id)))->toBe(1)
        ->and(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
    $this->pdfGenerator->shouldHaveReceived('generateProtocol')->once();
});

test('slow delivery resumes from its checkpoint before the worker timeout without resending completed PDFs', function () {
    $recipients = [];
    app(Nutgram::class)->shouldReceive('sendDocument')->twice()->andReturnUsing(function (...$args) use (&$recipients) {
        $recipients[] = $args[1];
        $this->effects->clock += 21;
    });
    expect(fn () => $this->effects->deliver($this->effectId))->toThrow(RequestEffectDeliveryDeferred::class);
    $steps = json_decode(DB::table('request_effects')->value('completed_steps'), true);
    expect($steps)->toContain('pdf:'.$this->author->id)->not->toContain('pdf:'.$this->approver->id);
    expect(DB::table('request_effects')->value('completed_at'))->toBeNull();

    $this->effects->deliver($this->effectId);
    expect($recipients)->toBe([$this->author->telegram_id, $this->approver->telegram_id])
        ->and(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
    $this->pdfGenerator->shouldHaveReceived('generateProtocol')->once();
});

test('delivery job releases a deferred delivery instead of reporting a transport failure', function () {
    $effects = Mockery::mock(RequestEffects::class);
    $effects->shouldReceive('deliver')->once()->with($this->effectId)->andThrow(new RequestEffectDeliveryDeferred);
    $job = Mockery::mock(DeliverRequestEffect::class, [$this->effectId])->makePartial();
    $job->shouldReceive('release')->once()->with(15);
    $job->handle($effects);
});

test('forbidden Telegram delivery waits while other recipients get their notifications and PDFs', function (string $errorMessage, string $reason) {
    $this->travelTo(now()->startOfSecond());
    Log::spy();
    $sent = [];
    $blocked = true;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, $chatId) use (&$sent, &$blocked, $errorMessage) {
        $sent[] = ['message', $chatId];
        if ($blocked && $chatId === $this->author->telegram_id) {
            throw new TelegramException($errorMessage, 403);
        }
    });
    $bot->shouldReceive('sendDocument')->andReturnUsing(function ($file, $chatId) use (&$sent) {
        $sent[] = ['pdf', $chatId];
    });
    app()->instance(Nutgram::class, $bot);

    $this->effects->deliver($this->effectId);
    $pending = DB::table('request_effects')->find($this->effectId);
    $steps = json_decode($pending->completed_steps, true);
    expect($pending->completed_at)->toBeNull()
        ->and($pending->retry_after_at)->toBe(now()->addHour()->toDateTimeString())
        ->and($steps)->toContain('message:'.$this->approver->id, 'pdf:'.$this->approver->id)
        ->and($steps)->not->toContain('message:'.$this->author->id, 'pdf:'.$this->author->id);
    Log::shouldHaveReceived('warning')->once()->with('telegram.request_delivery_deferred', Mockery::on(fn ($context) => $context['reason'] === $reason
        && ! str_contains(json_encode($context), 'private-sdk-value')));
    expect($this->author->fresh()->hasBlockedTelegramBot())->toBe($reason === 'bot_blocked');

    $before = $sent;
    $this->effects->deliver($this->effectId);
    Bus::fake();
    $this->artisan('requests:deliver-effects')->assertSuccessful();
    Bus::assertNotDispatched(DeliverRequestEffect::class);
    $this->effects->resumeTelegramFor($this->approver);
    expect(DB::table('request_effects')->value('retry_after_at'))->not->toBeNull()
        ->and($sent)->toBe($before);

    $blocked = false;
    $this->effects->resumeTelegramFor($this->author);
    expect(DB::table('request_effects')->value('retry_after_at'))->toBeNull();
    $this->artisan('requests:deliver-effects')->assertSuccessful();
    Bus::assertDispatched(DeliverRequestEffect::class, fn ($job) => $job->effectId === $this->effectId);
    $this->effects->deliver($this->effectId);

    expect(array_slice($sent, count($before)))->toBe([
        ['message', $this->author->telegram_id], ['pdf', $this->author->telegram_id],
    ])->and(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
    expect($this->author->fresh()->hasBlockedTelegramBot())->toBeFalse();
    $this->pdfGenerator->shouldHaveReceived('generateProtocol')->once();
})->with([
    ['Forbidden: bot was blocked by the user', 'bot_blocked'],
    ['Forbidden: user is deactivated', 'account_deactivated'],
    ["Forbidden: bot can't initiate conversation with a user", 'chat_not_started'],
    ['Forbidden: private-sdk-value', 'telegram_forbidden'],
]);

test('a delayed PDF becomes eligible at its retry time and retains successful checkpoints', function () {
    $attempts = [];
    app(Nutgram::class)->shouldReceive('sendDocument')->times(3)->andReturnUsing(function ($file, $chatId) use (&$attempts) {
        $attempts[] = $chatId;
        if (count($attempts) === 1) {
            throw new TelegramException('Forbidden: bot was blocked by the user', 403);
        }
    });
    $this->effects->deliver($this->effectId);
    $this->travel(61)->minutes();

    Bus::fake();
    $this->artisan('requests:deliver-effects')->assertSuccessful();
    Bus::assertDispatched(DeliverRequestEffect::class, fn ($job) => $job->effectId === $this->effectId);
    $this->effects->deliver($this->effectId);

    expect($attempts)->toBe([$this->author->telegram_id, $this->approver->telegram_id, $this->author->telegram_id])
        ->and($this->messages->messagesTo($this->author->telegram_id))->toHaveCount(1)
        ->and($this->messages->messagesTo($this->approver->telegram_id))->toHaveCount(1)
        ->and(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
});

test('a temporary failure for another recipient does not probe a forbidden chat again', function () {
    $attempts = [];
    $fail = true;
    app(Nutgram::class)->shouldReceive('sendDocument')->times(3)->andReturnUsing(function ($file, $chatId) use (&$attempts, &$fail) {
        $attempts[] = $chatId;
        if ($chatId === $this->author->telegram_id) {
            throw new TelegramException('Forbidden: bot was blocked by the user', 403);
        }
        if ($fail) {
            $fail = false;
            throw new ConnectException('private error', new Request('POST', 'https://example.test'));
        }
    });

    expect(fn () => $this->effects->deliver($this->effectId))->toThrow(RuntimeException::class)
        ->and(DB::table('request_effects')->value('retry_after_at'))->toBeNull();
    $this->effects->deliver($this->effectId);

    expect($attempts)->toBe([$this->author->telegram_id, $this->approver->telegram_id, $this->approver->telegram_id])
        ->and(DB::table('request_effects')->value('retry_after_at'))->not->toBeNull()
        ->and(DB::table('request_effects')->value('completed_at'))->toBeNull();
});
