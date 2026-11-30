<?php

namespace App\Console\Commands;

use App\Services\TelegramDeploymentNotifier;
use App\Services\TelegramSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class TelegramNotifyDeployment extends Command
{
    protected $signature = 'telegram:notify-deployment {result : success or failure} {sha : Full commit SHA} {--run= : GitHub Actions run ID}';

    protected $description = 'Send a deployment result using Telegram settings saved on the website';

    public function handle(TelegramDeploymentNotifier $notifier, TelegramSettings $storage): int
    {
        $result = $this->argument('result');
        $sha = $this->argument('sha');
        $run = $this->option('run');
        if (! in_array($result, ['success', 'failure'], true)
            || ! preg_match('/\A[0-9a-f]{40}\z/', $sha)
            || ($run !== null && ! preg_match('/\A[1-9][0-9]{0,19}\z/', $run))) {
            $this->error('Invalid deployment result, revision or run ID.');

            return self::INVALID;
        }

        try {
            $state = $storage->read();
            if ($state['unavailable']) {
                throw new \RuntimeException('Telegram settings are unavailable.');
            }
            $settings = $state['settings'];
            if (! $settings['deploy_notifications_enabled']) {
                $this->info('Telegram deployment notifications are disabled.');

                return self::SUCCESS;
            }
            $title = $result === 'success' ? '✅ OpenApproval: деплой завершён' : '❌ OpenApproval: ошибка деплоя';
            $url = 'https://github.com/willlrock/OpenApproval';
            $text = $title."\n".substr($sha, 0, 7)."\n".$url.'/commit/'.$sha;
            if ($run !== null) {
                $text .= "\n".$url.'/actions/runs/'.$run;
            }
            $notifier->send($settings, $text);
            $this->info('Telegram deployment notification sent.');

            return self::SUCCESS;
        } catch (\Throwable) {
            Log::warning('telegram.deployment_notification_failed');
            $this->error('Telegram notification failed. Check the saved chat and bot configuration.');

            return self::FAILURE;
        }
    }
}
