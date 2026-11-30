<?php

use App\Support\OnlineMigrationPolicy;
use Illuminate\Support\Facades\Schema;

test('payment parent lookup has a leading request index on the migrated database', function () {
    $indexes = collect(Schema::getIndexes('request_tranches'));

    expect($indexes->contains(fn (array $index) => ($index['columns'][0] ?? null) === 'approval_request_id'))->toBeTrue();
});

test('the exact online payment index migration is approved for deployment', function () {
    $name = '2026_10_29_000001_index_request_tranches_parent';
    OnlineMigrationPolicy::check([$name => database_path('migrations/'.$name.'.php')], base_path('ops/online-migrations.json'));

    expect(true)->toBeTrue();
});
