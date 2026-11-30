<?php

namespace App\Services;

use App\Support\RequestStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RequestDeliveryStatus
{
    public function failed(string $kind, int $id, int $revision, string $step, \Throwable $error): void
    {
        try {
            // Operational metadata only: never persist transport messages, URLs or payloads.
            $key = $this->key($kind, $id, $revision);
            $failures = Cache::get($key, []);
            $failures[$step] = [
                'step' => $this->stepLabel($step),
                'reason' => $error instanceof \Illuminate\Contracts\Cache\LockTimeoutException
                    ? 'Другая доставка ещё выполняется.'
                    : ($error instanceof \GuzzleHttp\Exception\TransferException ? 'Нет связи с внешним сервисом или превышено время ожидания.' : 'Ошибка подготовки или отправки. Подробности доступны в системном журнале.'),
                'at' => now()->toIso8601String(),
            ];
            Cache::put($key, $failures, now()->addDays(14));
        } catch (\Throwable) {
            // Diagnostics must never change the business operation or delivery checkpoint.
        }
    }

    public function succeeded(string $kind, int $id, int $revision, string $step): void
    {
        try {
            $key = $this->key($kind, $id, $revision);
            $failures = Cache::get($key, []);
            unset($failures[$step]);
            if ($failures) {
                Cache::put($key, $failures, now()->addDays(14));
            } else {
                Cache::forget($key);
            }
        } catch (\Throwable) {
            // A cache outage must not repeat an already sent document.
        }
    }

    public function overview(): array
    {
        $effects = DB::table('request_effects as d')->leftJoin('approval_requests as r', 'r.id', '=', 'd.approval_request_id')
            ->whereNull('d.completed_at')->selectRaw("'effect' as kind, d.id, d.approval_request_id as request_id, d.revision, d.event, d.created_at, d.last_attempt_at, d.completed_steps, r.name, r.revision as current_revision, r.deleted_at");
        $notices = DB::table('request_creation_notifications as d')->leftJoin('approval_requests as r', 'r.id', '=', 'd.approval_request_id')
            ->whereNull('d.delivered_at')->selectRaw("'creation' as kind, d.approval_request_id as id, d.approval_request_id as request_id, d.revision, 'created' as event, d.created_at, d.last_attempt_at, d.completed_steps, r.name, r.revision as current_revision, r.deleted_at");
        $rows = DB::query()->fromSub($effects->unionAll($notices), 'deliveries')
            ->orderBy('created_at')->orderBy('kind')->orderBy('id')->paginate(25)
            ->through(function ($row) {
                try {
                    $diagnostics = Cache::get($this->key($row->kind, $row->id, $row->revision), []);
                } catch (\Throwable) {
                    $diagnostics = [];
                }
                $failures = is_array($diagnostics) ? array_values($diagnostics) : [];
                $obsolete = ! $row->name || $row->deleted_at || (int) $row->revision !== (int) $row->current_revision;
                $steps = json_decode($row->completed_steps ?? '[]', true);
                $steps = is_array($steps) ? array_filter($steps, 'is_string') : [];
                $blocked = null;
                if (! $obsolete && $row->kind === 'creation') {
                    $level = 1;
                    foreach ($steps as $step) {
                        if (str_starts_with($step, 'level:')) {
                            $level = (int) substr($step, 6);
                        }
                    }
                    $request = \App\Models\ApprovalRequest::find($row->request_id);
                    if (! $request || $request->status !== RequestStatus::PENDING_APPROVAL || $request->expected_approval_level !== $level) {
                        $obsolete = true;
                    } else {
                        $approver = $request->approvals()->where('level', $level)->first()?->approver;
                        $blocked = ! $approver?->telegram_id ? 'У согласующего не привязан Telegram.'
                            : (! app(ApprovalParticipantPolicy::class)->canDecide($request, $approver) ? 'Согласующий недоступен. Проверьте маршрут заявки.' : null);
                    }
                }

                return [
                    'key' => $row->kind.':'.$row->id, 'request_id' => $row->request_id,
                    'name' => $row->name ?? 'Заявка недоступна', 'url' => $row->name && ! $row->deleted_at ? route('requests.detail', $row->request_id) : null,
                    'event' => $this->eventLabel($row->event), 'created_at' => $row->created_at,
                    'last_attempt_at' => $row->last_attempt_at, 'completed_steps' => count($steps),
                    'completed_categories' => array_values(array_unique(array_map($this->stepLabel(...), $steps))),
                    'failures' => $failures,
                    'state' => $obsolete ? 'Устаревшая запись: планировщик закроет её без отправки'
                        : ($blocked ?? ($failures ? 'Ожидает повторной попытки' : ($row->last_attempt_at ? 'Не завершено: причина не записана' : 'Ожидает первой попытки'))),
                ];
            });

        return ['deliveries' => $rows, 'summary' => [
            'effects' => DB::table('request_effects')->whereNull('completed_at')->count(),
            'notifications' => DB::table('request_creation_notifications')->whereNull('delivered_at')->count(),
        ]];
    }

    private function key(string $kind, int $id, int $revision): string
    {
        return 'request-delivery-diagnostic:'.$kind.':'.$id.':'.$revision;
    }

    private function stepLabel(string $step): string
    {
        return match (true) {
            $step === 'sheets' => 'Google Sheets',
            $step === 'pdf' => 'Подготовка PDF',
            str_starts_with($step, 'pdf:') => 'Отправка PDF',
            str_contains($step, 'attachment'), str_starts_with($step, 'file:') => 'Вложения',
            $step === 'delivery' => 'Обработка доставки',
            default => 'Уведомление Telegram',
        };
    }

    private function eventLabel(string $event): string
    {
        return match (true) {
            $event === 'created' => 'Первое уведомление согласующему',
            $event === 'paid' => 'Завершение оплаты',
            str_starts_with($event, 'approved:') => 'Решение согласования',
            str_starts_with($event, 'tranche:') => 'Изменение транша',
            str_starts_with($event, 'route-paused:') => 'Приостановка маршрута',
            str_starts_with($event, 'payment-rejected:') => 'Отказ в оплате',
            str_starts_with($event, 'approver-added:') => 'Добавление согласующего',
            $event === 'rejected' => 'Отклонение заявки',
            $event === 'revision_requested' => 'Возврат на доработку',
            $event === 'converted' => 'Передача снабжения на финансирование',
            $event === 'delivered' => 'Фиксация фактической поставки',
            $event === 'cancelled' => 'Отмена заявки',
            default => 'Обновление заявки',
        };
    }
}
