<?php

use App\Models\Supplier;
use App\Services\SupplierDirectory;
use App\Services\SupplierTableImport;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

beforeEach(function () {
    // No RefreshDatabase wrapper: exercise real top-level rollback/retry semantics
    // on a private SQLite connection, even during the PostgreSQL suite.
    config(['database.default' => 'supplier_retry_unit', 'database.connections.supplier_retry_unit' => [
        ...config('database.connections.sqlite'), 'database' => ':memory:',
    ]]);
    Schema::create('roles', function ($table) {
        $table->id();
        $table->string('name')->unique();
        $table->timestamps();
    });
    Schema::create('suppliers', function ($table) {
        $table->id();
        $table->string('name')->unique();
        $table->string('inn')->nullable();
        $table->string('description')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });
});

test('direct supplier save propagates a post-insert serialization failure instead of reporting phantom success', function () {
    $dispatcher = Supplier::getEventDispatcher();
    Supplier::setEventDispatcher(clone $dispatcher);
    $attempts = 0;
    Supplier::created(function () use (&$attempts) {
        $attempts++;
        throw new PDOException('Synthetic serialization failure after insertion', 40001);
    });
    try {
        $supplier = new Supplier(['name' => 'Direct failure', 'inn' => '001']);
        expect(fn () => $supplier->save())->toThrow(PDOException::class)
            ->and($attempts)->toBe(1)
            ->and(Supplier::count())->toBe(0);
    } finally {
        Supplier::setEventDispatcher($dispatcher);
    }
});

test('supplier resolver serialization retry rebuilds a model and returns one persisted row', function () {
    $dispatcher = Supplier::getEventDispatcher();
    Supplier::setEventDispatcher(clone $dispatcher);
    $attempts = 0;
    Supplier::created(function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new PDOException('Synthetic serialization failure after insertion', 40001);
        }
    });
    try {
        $supplier = app(SupplierDirectory::class)->resolve(['name' => 'Resolver retry', 'inn' => '001']);
        expect($attempts)->toBe(2)->and(Supplier::count())->toBe(1)
            ->and($supplier->fresh()->inn)->toBe('001');
    } finally {
        Supplier::setEventDispatcher($dispatcher);
    }
});

test('supplier import serialization retry rebuilds models and its identity index after rollback', function () {
    $dispatcher = Supplier::getEventDispatcher();
    Supplier::setEventDispatcher(clone $dispatcher);
    $failed = false;
    Supplier::created(function (Supplier $supplier) use (&$failed) {
        if ($supplier->name === 'Second retry' && ! $failed) {
            $failed = true;
            throw new PDOException('Synthetic serialization failure after insertion', 40001);
        }
    });
    try {
        $result = app(SupplierTableImport::class)->apply([['name' => 'First retry', 'inn' => '001'], ['name' => 'Second retry', 'inn' => '002']]);
        expect($failed)->toBeTrue()->and($result['accepted'])->toHaveCount(2)
            ->and(Supplier::orderBy('inn')->pluck('inn')->all())->toBe(['001', '002']);
    } finally {
        Supplier::setEventDispatcher($dispatcher);
    }
});
