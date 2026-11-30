<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ручное создание заявки на расход — для случаев, когда диалог в боте «умер»
 * (перезапуск/очистка кеша) и данные заявки известны, но кнопка «Подтвердить»
 * уже не работает.
 *
 * Пример:
 *  php artisan request:create-manual \
 *    --applicant="Демо заявитель" --project="Demo project" --supplier="Рынок" \
 *    --currency=UZS --tx=cash --deadline="11.06.2026" \
 *    --item="Материалы|Счёт № 123|250000|3.5" \
 *    --approver="Согласующий один" --approver="Согласующий два" \
 *    --notify
 */
class CreateManualRequest extends Command
{
    protected $signature = 'request:create-manual
        {--applicant=  : Заявитель — id, telegram_id или часть имени}
        {--project=    : Проект — id или часть названия}
        {--supplier=   : Поставщик (будет создан, если не найден)}
        {--currency=UZS : Валюта (USD|EUR|RUB|UZS)}
        {--tx=cash     : Способ оплаты (cash|bank)}
        {--deadline=   : Дедлайн в формате дд.мм.гггг}
        {--item=*      : Позиция "Название|Описание|Цена|Кол-во" (повторяемо)}
        {--approver=*  : Согласующие по порядку — id или часть имени (повторяемо)}
        {--notify      : Отправить уведомление первому согласующему в Telegram}
        {--force       : Не спрашивать подтверждение}';

    protected $description = 'Вручную создать заявку на расход (восстановление зависшего диалога бота)';

    public function handle(): int
    {
        $applicant = $this->resolveUser((string) $this->option('applicant'), 'заявитель');
        if (! $applicant) {
            return self::FAILURE;
        }

        $project = $this->resolveProject((string) $this->option('project'));
        if (! $project) {
            return self::FAILURE;
        }

        $currency = strtoupper((string) $this->option('currency'));
        if (! in_array($currency, ['USD', 'EUR', 'RUB', 'UZS'])) {
            $this->error("Недопустимая валюта: {$currency}");

            return self::FAILURE;
        }

        $tx = (string) $this->option('tx');
        if (! in_array($tx, ['cash', 'bank'])) {
            $this->error("Недопустимый способ оплаты: {$tx} (ожидается cash или bank)");

            return self::FAILURE;
        }

        try {
            $deadline = Carbon::createFromFormat('d.m.Y', (string) $this->option('deadline'))->startOfDay();
            if ($deadline->format('d.m.Y') !== (string) $this->option('deadline')) {
                throw new \InvalidArgumentException('Invalid date');
            }
        } catch (\Throwable) {
            $this->error('Укажите дедлайн в формате дд.мм.гггг, например --deadline="11.06.2026"');

            return self::FAILURE;
        }

        $items = [];
        foreach ((array) $this->option('item') as $raw) {
            $parts = array_map('trim', explode('|', $raw));
            if (count($parts) !== 4 || $parts[0] === '' || ! is_numeric($parts[2]) || ! is_numeric($parts[3])) {
                $this->error("Позиция должна иметь вид \"Название|Описание|Цена|Кол-во\": {$raw}");

                return self::FAILURE;
            }
            if (\Illuminate\Support\Facades\Validator::make(['price' => $parts[2], 'quantity' => $parts[3]], [
                'price' => 'required|numeric|min:0|max:1000000000|decimal:0,2',
                'quantity' => 'required|numeric|min:0.001|max:100000000|decimal:0,3',
            ])->fails()) {
                $this->error('Проверьте цену и количество: цена до 1 000 000 000 с 2 знаками, количество до 100 000 000 с 3 знаками.');

                return self::FAILURE;
            }
            $items[] = [
                'name' => $parts[0],
                'description' => $parts[1] !== '' ? $parts[1] : null,
                'price_per_unit' => (float) $parts[2],
                'quantity' => (float) $parts[3],
                'total_price' => \App\Support\RequestAmount::lineTotalCents($parts[3], $parts[2]) / 100,
            ];
        }
        if (empty($items)) {
            $this->error('Добавьте хотя бы одну позицию через --item="Название|Описание|Цена|Кол-во"');

            return self::FAILURE;
        }

        $approvers = [];
        foreach ((array) $this->option('approver') as $needle) {
            $approver = $this->resolveUser($needle, 'согласующий');
            if (! $approver) {
                return self::FAILURE;
            }
            $approvers[] = $approver;
        }
        if (empty($approvers)) {
            $this->error('Укажите хотя бы одного согласующего через --approver=');

            return self::FAILURE;
        }

        $supplierName = trim((string) $this->option('supplier'));

        $grandTotal = array_sum(array_column($items, 'total_price'));

        $this->info('Будет создана заявка:');
        $this->table(['Поле', 'Значение'], [
            ['Заявитель',  "{$applicant->full_name} (id {$applicant->id})"],
            ['Проект',     $project->name],
            ['Поставщик',  $supplierName !== '' ? $supplierName : '—'],
            ['Валюта',     $currency],
            ['Оплата',     $tx],
            ['Дедлайн',    $deadline->format('d.m.Y')],
            ['Итого',      number_format($grandTotal, 2, '.', ' ')." {$currency}"],
        ]);
        $this->table(
            ['Позиция', 'Цена', 'Кол-во', 'Сумма'],
            array_map(fn ($i) => [$i['name'], $i['price_per_unit'], $i['quantity'], $i['total_price']], $items)
        );
        $this->table(
            ['Уровень', 'Согласующий'],
            collect($approvers)->map(fn ($u, $i) => [$i + 1, "{$u->full_name}".($u->title ? " ({$u->title})" : '')])->all()
        );

        if (! $this->option('force') && ! $this->confirm('Создать заявку?', true)) {
            $this->warn('Отменено.');

            return self::SUCCESS;
        }

        try {
            $request = DB::transaction(function () use ($applicant, $project, $currency, $tx, $deadline, $items, $approvers, $supplierName) {
                $supplier = $supplierName !== '' ? app(\App\Services\SupplierDirectory::class)->resolve(['name' => $supplierName]) : null;

                return app(\App\Services\ApprovalRequestCreation::class)->create($applicant, [
                    'type' => 'approval', 'project_id' => $project->id, 'currency' => $currency,
                    'transaction_type' => $tx, 'supplier_id' => $supplier?->id, 'supplier_name' => $supplierName,
                    'deadline_date' => $deadline->toDateString(), 'items' => $items,
                    'approvers' => array_map(fn (User $user) => $user->id, $approvers),
                ], notify: (bool) $this->option('notify'));
            });
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->error(implode("\n", \Illuminate\Support\Arr::flatten($error->errors())));

            return self::FAILURE;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            $this->error($error->getMessage() ?: 'Заявитель или маршрут согласования недоступен.');

            return self::FAILURE;
        }

        $this->info("✅ Заявка #{$request->id} создана.");

        if ($this->option('notify')) {
            app(\App\Services\RequestCreationNotifier::class)->deliver($request->id);
            $this->info('Уведомление поставлено в надёжную очередь; неудачная отправка будет повторена.');
        } else {
            $this->warn('Уведомление согласующему НЕ отправлено (добавьте --notify).');
        }

        return self::SUCCESS;
    }

    protected function resolveUser(string $needle, string $label): ?User
    {
        $needle = trim($needle);
        if ($needle === '') {
            $this->error("Не указан {$label}.");

            return null;
        }

        $query = is_numeric($needle)
            ? User::where('id', (int) $needle)->orWhere('telegram_id', (int) $needle)
            : User::whereLike('full_name', "%{$needle}%");

        $matches = $query->get();

        if ($matches->isEmpty()) {
            $this->error("Не найден {$label}: «{$needle}»");

            return null;
        }
        if ($matches->count() > 1) {
            $this->error("Найдено несколько пользователей по «{$needle}» — уточните запрос:");
            $this->table(['id', 'Имя', 'Должность'], $matches->map(fn ($u) => [$u->id, $u->full_name, $u->title])->all());

            return null;
        }

        return $matches->first();
    }

    protected function resolveProject(string $needle): ?Project
    {
        $needle = trim($needle);
        if ($needle === '') {
            $this->error('Не указан проект.');

            return null;
        }

        $query = is_numeric($needle)
            ? Project::where('id', (int) $needle)
            : Project::whereLike('name', "%{$needle}%");

        $matches = $query->get();

        if ($matches->isEmpty()) {
            $this->error("Проект не найден: «{$needle}»");

            return null;
        }
        if ($matches->count() > 1) {
            $this->error("Найдено несколько проектов по «{$needle}» — уточните запрос:");
            $this->table(['id', 'Название'], $matches->map(fn ($p) => [$p->id, $p->name])->all());

            return null;
        }

        return $matches->first();
    }
}
