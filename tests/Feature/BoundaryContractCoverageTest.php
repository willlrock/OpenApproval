<?php

use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
});
test('readiness reports database failure and exposes only the local release identifier', function () {
    config(['queue.default' => 'database']);
    DB::shouldReceive('table')->once()->with('operational_heartbeats')->andThrow(new RuntimeException('Database unavailable'));
    $original = app()->basePath();
    $isolated = Storage::disk('local')->path('isolated');
    mkdir($isolated);
    file_put_contents($isolated.'/.release-sha', 'revision-fixture');
    try {
        app()->setBasePath($isolated);
        $response = app(\App\Http\Controllers\ReadinessController::class)();
        expect($response->getStatusCode())->toBe(503)->and($response->getData(true))->toBe(['status' => 'unavailable', 'release' => 'revision-fixture']);
    } finally {
        app()->setBasePath($original);
    }
});

test('a released container needs its own scheduler and queue heartbeats', function () {
    config(['queue.default' => 'database']);
    $path = Storage::disk('local')->path('release-fixture');
    mkdir($path);
    file_put_contents($path.'/.release-sha', 'current');
    $original = app()->basePath();
    $heartbeat = app(\App\Services\OperationalHeartbeat::class);
    $controller = app(\App\Http\Controllers\ReadinessController::class);
    try {
        app()->setBasePath($path);
        foreach (['scheduler', 'queue'] as $component) {
            DB::table('operational_heartbeats')->insert([
                ['component' => $component, 'last_seen_at' => now()],
                ['component' => $heartbeat->component($component, 'previous'), 'last_seen_at' => now()],
                ['component' => $component.':'.hash('sha256', 'current|previous-container'), 'last_seen_at' => now()],
            ]);
        }
        expect($controller()->getStatusCode())->toBe(503);
        $heartbeat->record('scheduler');
        expect($controller()->getStatusCode())->toBe(503);
        (new \App\Jobs\RecordQueueHeartbeat)->handle();
        expect($controller()->getData(true))->toBe(['status' => 'ok', 'release' => 'current']);
    } finally {
        app()->setBasePath($original);
    }
});
test('JSON login contracts distinguish temporary credentials and normal accounts', function (bool $temporary) {
    $user = User::factory()->role('requester')->create(['password_change_required' => $temporary]);
    $response = $this->postJson(route('login.store'), ['phone' => $user->phone, 'password' => 'password']);
    $response->assertOk()->assertJsonPath('two_factor', false);
    if ($temporary) {
        $response->assertJsonPath('redirect', route('user-password.edit'));
    }
})->with([true, false]);
test('temporary passwords cannot access business endpoints through JSON requests', function () {
    $user = User::factory()->role('requester')->create(['password_change_required' => true]);
    $this->actingAs($user)->getJson(route('dashboard'))->assertForbidden()->assertJsonPath('redirect', route('user-password.edit'));
});
test('model inverse relations preserve request participant and directory identities', function () {
    $owner = makeUserWithRole('requester');
    $project = makeProject();
    $owner->projects()->attach($project);
    $request = ApprovalRequest::create(['name' => 'Relations', 'type' => 'approval', 'status' => 'rejected', 'applicant_id' => $owner->id, 'project_id' => $project->id]);
    $item = $request->items()->create(['name' => 'Item', 'quantity' => 1]);
    $attachment = $request->attachments()->create(['file_type' => 'pdf', 'telegram_file_id' => 'file']);
    expect($item->approvalRequest->id)->toBe($request->id)->and($attachment->approvalRequest->id)->toBe($request->id)
        ->and($project->users()->sole()->id)->toBe($owner->id)->and($owner->roleRelation->users()->sole()->id)->toBe($owner->id);
    $policy = app(\App\Policies\ApprovalRequestPolicy::class);
    expect($policy->view($owner, $request))->toBeTrue()->and($policy->revise($owner, $request))->toBeTrue();
    $user = new User(['full_name' => 'Single']);
    expect($user->last_name)->toBe('Single')->and($user->isFinanceDirector())->toBeFalse();
});
test('redaction caps nesting and Sentry preserves only sanitized messages', function () {
    $data = 'leaf';
    for ($i = 0; $i < 12; $i++) {
        $data = ['child' => $data];
    }$safe = app(\App\Logging\Redactor::class)->value($data);
    expect(json_encode($safe))->toContain('[TRUNCATED]');
    $event = \Sentry\Event::createEvent();
    $event->setMessage('password=fixture-secret');
    $scrubbed = app(\App\Logging\ScrubSentryEvent::class)($event);
    expect($scrubbed->getMessage())->not->toContain('fixture-secret');
    \Illuminate\Support\Facades\Context::addHidden('observability_excluded', true);
    expect(app(\App\Logging\ScrubSentryEvent::class)($event))->toBeNull();
});
test('nested Telegram reply batches preserve the action result', function () {
    $bot = Mockery::mock(\SergiX44\Nutgram\Nutgram::class);
    $service = app(\App\Services\TelegramReplies::class);
    expect($service->run($bot, fn () => $service->run($bot, fn () => 42)))->toBe(42);
});
test('notification jobs expose retry and uniqueness contracts', function () {
    $job = new \App\Jobs\DeliverRequestEffect(17);
    expect($job->uniqueId())->toBe('17')->and($job->backoff())->toBe([15, 60, 180, 600]);
});

test('log sanitation rejects a logger without a Monolog processor contract', function () {
    $logger = new \Illuminate\Log\Logger(new \Psr\Log\NullLogger);
    expect(fn () => app(\App\Logging\SanitizeLogs::class)($logger))->toThrow(LogicException::class, 'SanitizeLogs requires a Monolog logger.');
});
test('Telegram middleware lets system updates without a user ID continue', function () {
    $bot = Mockery::mock(\SergiX44\Nutgram\Nutgram::class);
    $bot->shouldReceive('userId')->once()->andReturnNull();
    $passed = false;
    app(\App\Telegram\Middleware\EnsureActiveAccount::class)($bot, function ($received) use ($bot, &$passed) {
        expect($received)->toBe($bot);
        $passed = true;
    });
    expect($passed)->toBeTrue();
});

test('creation callback scoping preserves external URL buttons', function () {
    [$bot,$state] = flowBot(makeUserWithRole('requester'));
    $dialog = new class extends \App\Telegram\Conversations\CreateApprovalRequest
    {
        public function sendExternalLink(\SergiX44\Nutgram\Nutgram $bot): void
        {
            $keyboard = \SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup::make()->addRow(\SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton::make('Open request', url: 'https://example.test/request'));
            $this->sendConversationMessage($bot, 'Details', reply_markup: $keyboard);
        }
    };
    $dialog->sendExternalLink($bot);
    expect(json_encode(end($state->messages)['reply_markup']))->toContain('https:\/\/example.test\/request')->not->toContain('callback_data');
});
