<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    seedRoles();
});
test('deadline command dispatches the requested queue stage without delivering messages synchronously', function (string $stage, string $class) {
    Bus::fake();
    $this->artisan('deadlines:check', ['--stage' => $stage])->assertSuccessful();
    Bus::assertDispatched($class);
})->with([['stuck', \App\Jobs\Deadline\NotifyStuckApprovalsJob::class], ['payment', \App\Jobs\Deadline\NotifyPaymentDeadlinesJob::class], ['supply', \App\Jobs\Deadline\NotifySupplyDeadlinesJob::class]]);
test('deadline sweep dispatches its ordered job chain', function () {
    Bus::fake();
    (new \App\Jobs\Deadline\CheckDeadlinesJob)->handle();
    Bus::assertChained([\App\Jobs\Deadline\NotifyStuckApprovalsJob::class, \App\Jobs\Deadline\NotifyPaymentDeadlinesJob::class, \App\Jobs\Deadline\NotifySupplyDeadlinesJob::class, \App\Jobs\Deadline\NotifyOverdueRequestsJob::class]);
});
test('queue processing attaches safe job metadata to logging context', function () {
    $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $job->shouldReceive('payload')->andReturn([]);
    $job->shouldReceive('resolveName')->andReturn(\App\Jobs\SendTelegramReply::class);
    $job->shouldReceive('getJobId')->andReturn('job-fixture');
    $job->shouldReceive('getQueue')->andReturn('deadlines');
    $job->shouldReceive('attempts')->andReturn(1);
    Event::dispatch(new \Illuminate\Queue\Events\JobProcessing('database', $job));
    expect(Context::get('source'))->toBe('queue')->and(Context::get('job_id'))->toBe('job-fixture');
});
test('two factor rate limit buckets are separated by the pending account', function () {
    $request = \Illuminate\Http\Request::create('/two-factor-challenge');
    $request->setLaravelSession(app('session.store'));
    $limiter = \Illuminate\Support\Facades\RateLimiter::limiter('two-factor');
    $request->session()->put('login.id', 17);
    $first = $limiter($request);
    $request->session()->put('login.id', 18);
    $second = $limiter($request);
    expect($first->key)->not->toBe($second->key);
});
test('online migration command refuses non PostgreSQL databases before applying pending migrations', function () {
    $policy = json_decode(file_get_contents(base_path('ops/online-migrations.json')), true);
    $name = array_key_first($policy);
    $files = [$name => database_path('migrations/'.$name.'.php')];
    $repository = Mockery::mock();
    $repository->shouldReceive('getRan')->once()->andReturn([]);
    $migrator = Mockery::mock(\Illuminate\Database\Migrations\Migrator::class);
    $migrator->shouldReceive('repositoryExists')->once()->andReturn(true);
    $migrator->shouldReceive('getMigrationFiles')->once()->andReturn($files);
    $migrator->shouldReceive('getRepository')->once()->andReturn($repository);
    $migrator->shouldNotReceive('run');
    app()->instance('migrator', $migrator);
    $database = \Illuminate\Support\Facades\DB::getFacadeRoot();
    $connection = Mockery::mock(\Illuminate\Database\Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('sqlite');
    \Illuminate\Support\Facades\DB::shouldReceive('connection')->once()->andReturn($connection);
    try {
        $this->artisan('deployment:migrate')->expectsOutputToContain('Online production migrations require PostgreSQL')->assertFailed();
    } finally {
        \Illuminate\Support\Facades\DB::swap($database);
    }
});

test('observability command refuses a Sentry transport result that is not successful', function () {
    config(['sentry.dsn' => 'https://public@example.test/1']);
    $this->mock(\App\Services\RuntimeLoggingSettings::class)->shouldReceive('apply')->andReturnNull();
    $client = Mockery::mock(\Sentry\ClientInterface::class);
    $client->shouldReceive('flush')->with(5)->once()->andReturn(new \Sentry\Transport\Result(\Sentry\Transport\ResultStatus::unknown()));
    $client->shouldReceive('flush')->withNoArgs()->andReturn(new \Sentry\Transport\Result(\Sentry\Transport\ResultStatus::success()));
    $hub = Mockery::mock(\Sentry\State\HubInterface::class);
    $hub->shouldReceive('captureMessage')->once()->andReturn(new \Sentry\EventId('01234567890123456789012345678901'));
    $hub->shouldReceive('getClient')->andReturn($client);
    app()->instance(\Sentry\State\HubInterface::class, $hub);
    $this->artisan('observability:check', ['--send' => true])->expectsOutputToContain('Sentry did not confirm transport completion')->assertFailed();
});

test('observability command accepts an explicitly successful Sentry transport result', function () {
    config(['sentry.dsn' => 'https://public@example.test/1']);
    $this->mock(\App\Services\RuntimeLoggingSettings::class)->shouldReceive('apply')->andReturnNull();
    $client = Mockery::mock(\Sentry\ClientInterface::class);
    $client->shouldReceive('flush')->andReturn(new \Sentry\Transport\Result(\Sentry\Transport\ResultStatus::success()));
    $hub = Mockery::mock(\Sentry\State\HubInterface::class);
    $hub->shouldReceive('captureMessage')->once()->andReturn(new \Sentry\EventId('01234567890123456789012345678901'));
    $hub->shouldReceive('getClient')->andReturn($client);
    app()->instance(\Sentry\State\HubInterface::class, $hub);
    $this->artisan('observability:check', ['--send' => true])->expectsOutputToContain('Sentry transport completed')->assertSuccessful();
});

test('console and worker entrypoints refresh runtime logging at execution time', function () {
    $this->mock(\App\Services\RuntimeLoggingSettings::class)->shouldReceive('apply')->twice()->andReturnNull();
    $input = new \Symfony\Component\Console\Input\ArrayInput([]);
    $output = new \Symfony\Component\Console\Output\NullOutput;
    Event::dispatch(new \Illuminate\Console\Events\CommandStarting('observability:check', $input, $output));
    Event::dispatch(new \Illuminate\Console\Events\CommandStarting('config:cache', $input, $output));
    Event::dispatch(new \Illuminate\Queue\Events\Looping('database', 'default'));
    expect(Context::get('command'))->toBe('config:cache')->and(Context::get('source'))->toBe('console');
});
