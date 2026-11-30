<?php

use Illuminate\Support\Facades\DB;

// scripts/test-coverage.py names the driver of each pass. phpunit.xml defaults to
// SQLite, so a configuration mistake could otherwise run the PostgreSQL pass on
// SQLite without any test failing. CI also pins the production PostgreSQL major.
test('the coverage matrix runs each pass on the database it selected', function () {
    $expected = (string) getenv('TEG_EXPECTED_DB_DRIVER');
    if ($expected === '') {
        $this->markTestSkipped('Only scripts/test-coverage.py declares the expected database driver.');
    }

    expect(DB::connection()->getDriverName())->toBe($expected);

    $major = (string) getenv('TEG_EXPECTED_PG_MAJOR');
    if ($expected === 'pgsql' && $major !== '') {
        $version = (int) DB::selectOne('SHOW server_version_num')->server_version_num;
        expect(intdiv($version, 10000))->toBe((int) $major);
    }
});
