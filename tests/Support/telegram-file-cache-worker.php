<?php

use App\Services\TelegramFileCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Media\File;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[$script, $root, $mode] = $argv;
config([
    'nutgram.routes' => false,
    'cache.default' => 'file',
    'cache.stores.file.path' => $root.'/locks',
    'cache.stores.file.lock_path' => $root.'/locks',
    'filesystems.disks.local.root' => $root.'/files',
]);
Cache::purge('file');
$file = new File;
$file->file_path = 'documents/proof.pdf';
$file->file_size = 5;
$bot = Mockery::mock(Nutgram::class);
$bot->shouldReceive('getFile')->andReturn($file);
$app->instance(Nutgram::class, $bot);
Http::preventStrayRequests();
Http::fake(function () use ($root, $mode) {
    file_put_contents($root.'/downloads', "download\n", FILE_APPEND | LOCK_EX);
    if ($mode !== 'owner') {
        throw new RuntimeException('The waiting process started a second download.');
    }
    file_put_contents($root.'/ready', 'ready');
    // Start the slow interval only after the other process has booted. Even on
    // a loaded CI runner its lock wait must exceed the old five-second budget.
    $deadline = microtime(true) + 10;
    while (! is_file($root.'/waiter-ready') && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($root.'/waiter-ready')) {
        throw new RuntimeException('The waiting process did not start.');
    }
    usleep(6_500_000);

    return Http::response('proof');
});
try {
    if ($mode === 'waiter') {
        file_put_contents($root.'/waiter-ready', 'ready');
    }
    $path = app(TelegramFileCache::class)->resolve('telegram_file_race_123');
    echo json_encode(['path' => $path, 'contents' => file_get_contents($root.'/files/'.$path)], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    // Class only: a transport exception could otherwise contain credentials.
    fwrite(STDERR, get_class($error));
    exit(1);
}
