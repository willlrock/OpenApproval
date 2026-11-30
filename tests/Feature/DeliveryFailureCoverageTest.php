<?php

use App\Jobs\SendTelegramBroadcastJob;
use App\Models\TelegramBroadcast;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

beforeEach(function () {
    seedRoles();
});

it('retries a throttled final report and records a permanently unavailable report', function (int $code) {
    $admin = makeUserWithRole('admin');
    $broadcast = TelegramBroadcast::create(['created_by' => $admin->id, 'admin_chat_id' => $admin->telegram_id, 'text' => 'Notice', 'recipients' => [], 'status' => 'completed']);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andThrow(new TelegramException('Unavailable', $code, parameters: ['retry_after' => 13]));
    $job = new SendTelegramBroadcastJob($broadcast->id);
    $queue = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    if ($code === 429) {
        $queue->shouldReceive('release')->once()->with(13);
    } else {
        $queue->shouldNotReceive('release');
    }$job->setJob($queue)->handle($bot);
    expect($broadcast->fresh()->report_sent_at === null)->toBe($code === 429)->and($broadcast->fresh()->cursor)->toBe(0);
})->with([429, 403]);

it('isolates failure report errors after a broadcast exhausts retries', function () {
    $admin = makeUserWithRole('admin');
    $broadcast = TelegramBroadcast::create(['created_by' => $admin->id, 'admin_chat_id' => $admin->telegram_id, 'text' => 'Notice', 'recipients' => [], 'status' => 'queued']);
    $this->mock(Nutgram::class)->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('Transport unavailable'));
    $job = new SendTelegramBroadcastJob($broadcast->id);
    $job->failed(new RuntimeException('Attempts exhausted'));
    expect($broadcast->fresh()->status)->toBe('failed')->and($broadcast->fresh()->report_sent_at)->toBeNull();
    $job->failed(null);
    expect($job->middleware())->toHaveCount(1)->and($job->middleware()[0]->key)->toBe('telegram-broadcast');
});
