<?php

use App\Jobs\Deadline\CheckDeadlinesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Дважды в день: утренняя и вечерняя проверка дедлайнов.
Schedule::job(new CheckDeadlinesJob)
    ->dailyAt('09:00')
    ->timezone(config('app.timezone'))
    ->name('deadlines:morning')
    ->withoutOverlapping();

Schedule::job(new CheckDeadlinesJob)
    ->dailyAt('17:00')
    ->timezone(config('app.timezone'))
    ->name('deadlines:evening')
    ->withoutOverlapping();

// Durable first-approver notifications: failures never roll back a submitted request.
Artisan::command('requests:notify-created', function () {
    \Illuminate\Support\Facades\DB::table('request_creation_notifications')->whereNull('delivered_at')
        ->orderByRaw('COALESCE(last_attempt_at, created_at)')->orderBy('approval_request_id')->limit(100)->pluck('approval_request_id')
        ->each(fn ($id) => \App\Jobs\DeliverRequestCreationNotification::dispatch((int) $id));
})->purpose('Retry pending first-approver notifications');
// These bounded database dispatchers must recover after a lost scheduler.
// Five minutes exceeds their normal runtime; worker deliveries remain separately locked.
Schedule::command('requests:notify-created')->everyMinute()->withoutOverlapping(5);

Artisan::command('requests:deliver-effects', function () {
    \Illuminate\Support\Facades\DB::table('request_effects')
        ->leftJoin('approval_requests', 'approval_requests.id', '=', 'request_effects.approval_request_id')
        ->whereNull('request_effects.completed_at')
        ->where(fn ($query) => $query->whereNull('retry_after_at')->orWhere('retry_after_at', '<=', now()))
        ->orderByRaw('COALESCE(request_effects.last_attempt_at, request_effects.created_at)')->orderBy('request_effects.id')->limit(100)
        ->get(['request_effects.id', 'request_effects.event', 'approval_requests.type'])
        ->each(fn ($effect) => \App\Jobs\DeliverRequestEffect::dispatch((int) $effect->id,
            $effect->type === 'management_document' && str_starts_with($effect->event, 'approved:')));
})->purpose('Deliver committed request events with retries');
Schedule::command('requests:deliver-effects')->everyMinute()->withoutOverlapping(5);

Schedule::command('operations:prune --apply')->dailyAt('03:40')
    ->timezone(config('app.timezone'))->withoutOverlapping();

Artisan::command('requests:expire-drafts', function () {
    app(\App\Services\RequestDraftRetention::class)->run(app(\App\Services\DeadlineNotifier::class));
})->purpose('Warn about and delete abandoned request drafts');
Schedule::command('requests:expire-drafts')->dailyAt('03:50')
    ->timezone(config('app.timezone'))->withoutOverlapping(5)->runInBackground();

// Run outside the queues so a stuck delivery consumer cannot hide its own backlog.
Schedule::command('operations:monitor --notify --scheduled')->everyMinute()->withoutOverlapping(5);

Schedule::call(function () {
    app(\App\Services\OperationalHeartbeat::class)->record('scheduler');
    \App\Jobs\RecordQueueHeartbeat::dispatch();
})->everyMinute()->name('operations:heartbeat')->withoutOverlapping(5);
