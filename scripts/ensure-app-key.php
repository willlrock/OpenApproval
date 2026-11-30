<?php

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment(['local', 'testing'])) {
    fwrite(STDERR, "Local setup cannot generate keys in this environment.\n");
    exit(1);
}

if (config('app.key')) {
    fwrite(STDOUT, "Existing APP_KEY preserved.\n");
    exit(0);
}

exit($kernel->call('key:generate', ['--no-interaction' => true]));
