<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuthorRequestCancellation;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class CancelInactiveAuthorRequests extends Command
{
    protected $signature = 'requests:cancel-inactive-authors
        {--user= : ID одного деактивированного автора}
        {--apply : Отменить подходящие заявки}
        {--actor= : ID активного одобренного суперадмина для записи в историю при --apply}
        {--notify : Поставить Telegram-уведомления в очередь при --apply}';

    protected $description = 'Найти и при необходимости отменить открытые заявки ранее деактивированных авторов';

    public function handle(AuthorRequestCancellation $cancellation): int
    {
        $apply = (bool) $this->option('apply');
        $notify = (bool) $this->option('notify');
        if ($notify && ! $apply) {
            $this->error('Флаг --notify применяется вместе с --apply.');

            return self::INVALID;
        }

        $authorId = $this->input->hasParameterOption('--user', true)
            ? filter_var($this->option('user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;
        if ($authorId === false || ($authorId !== null && ! User::where('is_active', false)->whereKey($authorId)->exists())) {
            $this->error('Укажите в --user ID деактивированного пользователя.');

            return self::INVALID;
        }

        $actor = null;
        if ($apply) {
            $actorId = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $actor = $actorId === false ? null : User::find($actorId);
            if (! $actor?->isApproved() || ! $actor->isSuperAdmin()) {
                $this->error('Укажите в --actor ID активного одобренного суперадмина.');

                return self::INVALID;
            }
        }

        $found = 0;
        $cancelled = 0;
        foreach ($cancellation->inactiveAuthorRequests($authorId)->lazyById(100) as $request) {
            $author = $request->supplyApplicant ?? $request->applicant;
            if ($author === null) {
                continue;
            }

            $found++;
            $result = 'К отмене';
            if ($actor !== null) {
                $changed = $cancellation->cancelForInactiveAuthor($request->id, $author->id, $actor, $notify);
                $cancelled += (int) $changed;
                $result = $changed ? 'Отменена' : 'Пропущена после повторной проверки';
            }

            $line = sprintf('%s #%d | %s | %s | %s (ID %d)', $result, $request->id, $request->status,
                $request->name, $author->full_name, $author->id);
            $this->output->writeln(preg_replace('/\p{Cc}/u', ' ', $line) ?? $line, OutputInterface::OUTPUT_RAW);
        }

        if ($apply) {
            $this->info('Отменено заявок: '.$cancelled.'. Пропущено: '.($found - $cancelled).'.');
        } else {
            $this->info('Предпросмотр. К отмене: '.$found.'. Для применения используйте --apply --actor=ID.');
        }

        return self::SUCCESS;
    }
}
