<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

pest()->extend(Tests\TestCase::class);
test('timezone maintenance emits only supported existing columns in one transaction', function (string $driver) {
    $connection = Mockery::mock();
    $connection->shouldReceive('getDriverName')->andReturn($driver);
    $connection->shouldReceive('getDatabaseName')->andReturn('test_fixture');
    Schema::swap(Mockery::mock());
    DB::shouldReceive('connection')->andReturn($connection);
    Schema::shouldReceive('hasTable')->andReturnUsing(fn ($table) => $table === 'users');
    Schema::shouldReceive('getColumnType')->andReturn('timestamp');
    Schema::shouldReceive('hasColumn')->andReturnUsing(fn ($table, $column) => $column === 'created_at');
    $query = Mockery::mock();
    $query->shouldReceive('count')->once()->andReturn(2);
    DB::shouldReceive('table')->once()->with('users')->andReturn($query);
    DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($action) => $action());
    $sql = null;
    DB::shouldReceive('update')->once()->andReturnUsing(function ($statement) use (&$sql) {
        $sql = $statement;

        return 2;
    });
    $this->artisan('timezone:shift', ['--hours' => 5, '--force' => true])->assertSuccessful();
    expect($sql)->toContain($driver === 'pgsql' ? "INTERVAL '5 hours'" : 'INTERVAL 5 HOUR')->not->toContain('updated_at');
})->with(['pgsql', 'mysql']);
test('timezone maintenance preview and declined confirmation never write timestamps', function (string $action) {
    $connection = Mockery::mock();
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getDatabaseName')->andReturn('test_fixture');
    Schema::swap(Mockery::mock());
    DB::shouldReceive('connection')->andReturn($connection);
    Schema::shouldReceive('hasTable')->andReturn(false);
    DB::shouldReceive('update')->never();
    $command = $this->artisan('timezone:shift', ['--hours' => 5, '--dry-run' => $action === 'preview']);
    if ($action === 'preview') {
        $command->assertSuccessful();

        return;
    }
    $command->expectsConfirmation('Did you take a fresh database backup?', $action === 'second' ? 'yes' : 'no');
    if ($action === 'second') {
        $command->expectsConfirmation('Apply 5-hour shift on db [test_fixture] now?', 'no');
    }
    $command->assertFailed();
})->with(['preview', 'first', 'second']);

test('timezone maintenance refuses unsupported database dialects before scanning tables', function () {
    $connection = Mockery::mock();
    $connection->shouldReceive('getDriverName')->andReturn('sqlite');
    $connection->shouldReceive('getDatabaseName')->andReturn(':memory:');
    DB::shouldReceive('connection')->andReturn($connection);
    $this->artisan('timezone:shift', ['--hours' => 5])->assertFailed();
});
