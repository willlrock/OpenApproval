<?php

namespace App\Providers;

use App\Http\Responses\LoginResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(\App\Services\RuntimeLoggingSettings::class);
        $this->app->scoped(\App\Services\TelegramReplies::class);
        $this->app->scoped(\App\Services\SupplierDirectory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Preserve group write access for files shared by PHP-FPM and workers.
        if (PHP_OS_FAMILY !== 'Windows') {
            umask(0007);
        }
        $this->configureDefaults();
        // Apply at execution time, so config:cache never embeds secrets from the web store.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            if (! in_array($event->command, ['config:cache', 'config:clear', 'optimize', 'optimize:clear', 'package:discover'], true)) {
                app(\App\Services\RuntimeLoggingSettings::class)->apply();
            }
        });
        \Illuminate\Support\Facades\Queue::looping(fn () => app(\App\Services\RuntimeLoggingSettings::class)->apply());
        $flush = fn () => app(\Sentry\State\HubInterface::class)->getClient()?->flush();
        \Illuminate\Support\Facades\Queue::after($flush);
        \Illuminate\Support\Facades\Queue::exceptionOccurred($flush);
        $this->app->terminating($flush);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(8)->letters()->numbers());
    }
}
