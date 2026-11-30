<?php

// This bootstrap is used only by the CLI fixture and the loopback test router.
// It never loads the checkout .env, production caches, DB or storage directory.
$runtime = realpath((string) getenv('TEG_BROWSER_RUNTIME'));
if (! $runtime || dirname($runtime) !== realpath(sys_get_temp_dir())
    || ! str_starts_with(basename($runtime), 'teg-browser-')
    || ! is_file($runtime.'/.browser-fixture')) {
    throw new RuntimeException('A disposable browser fixture is required.');
}
$settings = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:18191',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('B', 32)),
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $runtime.'/database.sqlite', 'DB_URL' => '',
    'LARAVEL_STORAGE_PATH' => $runtime, 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file',
    'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => '', 'SESSION_COOKIE' => 'teg_browser_session',
    'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'sqlite', 'MAIL_MAILER' => 'array',
    'FILESYSTEM_DISK' => 'local', 'LOG_CHANNEL' => 'single', 'TRACKER_ENABLED' => 'false',
    'TELEGRAM_TOKEN' => '', 'TELEGRAM_PROXY' => '', 'TELEGRAM_WEBHOOK_SECRET' => '',
    'SENTRY_LARAVEL_DSN' => '', 'VITE_SENTRY_DSN' => '', 'GOOGLE_APPLICATION_CREDENTIALS' => '',
    'APP_CONFIG_CACHE' => $runtime.'/bootstrap/config.php',
    'APP_SERVICES_CACHE' => $runtime.'/bootstrap/services.php',
    'APP_PACKAGES_CACHE' => $runtime.'/bootstrap/packages.php',
    'APP_ROUTES_CACHE' => $runtime.'/bootstrap/routes.php',
    'APP_EVENTS_CACHE' => $runtime.'/bootstrap/events.php',
];
foreach ($settings as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->addAbsoluteCachePathPrefix($runtime.'/');
$app->useEnvironmentPath($runtime)->loadEnvironmentFrom('.env.browser-unused');

return $app;
