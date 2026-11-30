<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;

class RuntimeLoggingSettings
{
    private ?array $baseline = null;

    private ?string $revision = null;

    public function apply(): void
    {
        $config = app(Repository::class);
        $keys = ['logging', 'sentry.dsn', 'observability.frontend_dsn', 'observability.slow_request_ms'];
        $this->baseline ??= array_combine($keys, array_map(fn ($key) => $config->get($key), $keys));
        try {
            $values = app(InfrastructureSettings::class)->read()['logging'] ?? null;
        } catch (\Throwable) {
            // Preserve local error reporting; never reactivate an old remote DSN on corruption.
            $values = ['channel' => 'daily', 'level' => 'warning', 'days' => 14,
                'slow_request_ms' => 2000, 'sentry_enabled' => false];
        }
        $revision = json_encode($values);
        if ($this->revision === $revision) {
            return;
        }
        $this->revision = $revision;
        $config->set($this->baseline);
        if ($values !== null) {
            $config->set('logging.default', $values['channel']);
            $config->set('logging.channels.stack.channels', ['stderr', 'daily']);
            foreach (['single', 'daily', 'stderr'] as $channel) {
                $config->set("logging.channels.$channel.level", $values['level']);
            }
            $config->set('logging.channels.daily.days', $values['days']);
            $config->set('observability.slow_request_ms', $values['slow_request_ms']);
            $config->set('sentry.dsn', $values['sentry_enabled'] ? ($values['backend_dsn'] ?? null) : null);
            $config->set('observability.frontend_dsn', $values['sentry_enabled'] ? ($values['frontend_dsn'] ?? null) : null);
        }
        if (app()->resolved('log')) {
            foreach (array_keys((array) app('log')->getChannels()) as $channel) {
                app('log')->forgetChannel($channel);
            }
        }
        // Long-lived queue workers keep their scope, but use the newly configured client.
        if (app()->resolved(\Sentry\State\HubInterface::class)) {
            app(\Sentry\State\HubInterface::class)->bindClient(app(\Sentry\ClientBuilder::class)->getClient());
        }
    }
}
