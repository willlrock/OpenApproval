<?php

use App\Services\SystemLogReader;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});
it('reports a log becoming unavailable between stat and open without hiding other configured logs', function () {
    $path = Storage::disk('local')->path('unavailable.log');
    file_put_contents($path, 'entry');
    $reader = new class extends SystemLogReader
    {
        protected function openFile(string $path): mixed
        {
            return false;
        }
    };
    $result = $reader->readConfigured(['default' => 'daily', 'channels' => ['daily' => ['driver' => 'single', 'path' => $path]]]);
    expect($result)->toBe(['entries' => [], 'unavailable' => true, 'limited' => false]);
});
it('caps log entries at 200 and marks the result as limited', function () {
    $path = Storage::disk('local')->path('large.log');
    file_put_contents($path, str_repeat("[2026-10-26 10:00:00] testing.INFO: Safe diagnostic\n", 205));
    $result = app(SystemLogReader::class)->read($path);
    expect($result['entries'])->toHaveCount(200)->and($result['limited'])->toBeTrue();
});
it('filters log search results without returning unmatched messages', function () {
    $path = Storage::disk('local')->path('search.log');
    file_put_contents($path, "[2026-10-26 10:00:00] testing.INFO: Message outside query\n");
    $result = app(SystemLogReader::class)->read($path, ['search' => 'missing']);
    expect($result)->toBe(['entries' => [], 'unavailable' => false, 'limited' => false]);
});
