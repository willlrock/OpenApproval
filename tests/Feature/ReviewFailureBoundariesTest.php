<?php

use App\Models\ApprovalRequest;
use App\Models\RequestDraft;
use App\Models\Supplier;
use App\Services\RequestDeliveryStatus;
use App\Services\RequestEffects;
use App\Services\RequestItemsTable;
use App\Services\SupplierTableImport;
use App\Services\TabularFileReader;
use App\Services\TrancheWorkflow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    fakeBot();
    Storage::fake('local');
    $this->withoutVite();
    $this->actor = makeUserWithRole('superadmin');
    $this->project = makeProject();
    $this->record = ApprovalRequest::create(['name' => 'Failure boundaries', 'type' => 'approval', 'status' => 'approved',
        'applicant_id' => $this->actor->id, 'project_id' => $this->project->id, 'total_price' => 100, 'currency' => 'UZS', 'transaction_type' => 'bank']);
});

test('spreadsheet bounds reject missing oversized wide and long files before importing rows', function () {
    $reader = app(TabularFileReader::class);
    expect(fn () => $reader->rows(storage_path('missing-table.csv'), 'table.csv', 1))->toThrow(ValidationException::class);
    $path = tempnam(sys_get_temp_dir(), 'table-boundary-');
    $book = new Spreadsheet;
    try {
        $stream = fopen($path, 'w');
        ftruncate($stream, 20 * 1024 * 1024 + 1);
        fclose($stream);
        expect(fn () => $reader->rows($path, 'table.csv', 1))->toThrow(ValidationException::class, __('bot.table_bad_file', [], 'ru'));
        $book->getActiveSheet()->fromArray([['name'], ['First'], ['Second']]);
        (new Xlsx($book))->save($path);
        clearstatcache(true, $path);
        expect(fn () => $reader->rows($path, 'table.xlsx', 1))->toThrow(ValidationException::class, __('bot.table_limit', ['limit' => 1], 'ru'));
        $book->getActiveSheet()->setCellValue('AY1', 'column 51');
        (new Xlsx($book))->save($path);
        clearstatcache(true, $path);
        expect(fn () => $reader->rows($path, 'table.xlsx', 100))->toThrow(ValidationException::class, __('bot.table_columns', [], 'ru'));
        file_put_contents($path, implode(';', range(1, 51))."\n");
        clearstatcache(true, $path);
        expect(fn () => $reader->rows($path, 'table.csv', 100))->toThrow(ValidationException::class, __('bot.table_columns', [], 'ru'));
    } finally {
        unlink($path);
        $book->disconnectWorksheets();
    }
});

test('Windows Excel CSV preserves Cyrillic names and leading zero INNs', function () {
    $path = tempnam(sys_get_temp_dir(), 'table-1251-');
    try {
        file_put_contents($path, mb_convert_encoding("название;инн\nРомашка;001234\n", 'Windows-1251', 'UTF-8'));
        $plan = app(SupplierTableImport::class)->preview($path, 'suppliers.csv');
        expect($plan['accepted'][0]['name'])->toBe('Ромашка')->and($plan['accepted'][0]['inn'])->toBe('001234');
    } finally {
        unlink($path);
    }
});

test('item total overflow rejects the complete import and preserves the physical row number', function () {
    $path = tempnam(sys_get_temp_dir(), 'table-overflow-');
    try {
        file_put_contents($path, "name;quantity;price\nGood;1;1\nOverflow;100000000;1000000000\n");
        try {
            app(RequestItemsTable::class)->parse($path, 'items.csv');
            $this->fail('Overflowing line accepted');
        } catch (ValidationException $error) {
            expect(implode(' ', $error->errors()['file']))->toContain('3', __('bot.table_total_overflow', [], 'ru'));
        }
    } finally {
        unlink($path);
    }
    expect(fn () => app(SupplierTableImport::class)->plan(array_fill(0, 1001, ['name' => 'Vendor'])))->toThrow(ValidationException::class);
    expect(Supplier::count())->toBe(0);
});

test('web import errors preserve the draft and redact unexpected backend details', function (bool $expected) {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'payload' => ['items' => [['name' => 'Keep']]]]);
    Storage::disk('local')->put('items.csv', 'uploaded table');
    $file = $draft->files()->create(['name' => 'items.csv', 'path' => 'items.csv', 'file_type' => 'document']);
    $error = $expected ? ValidationException::withMessages(['file' => 'Invalid row 2']) : new RuntimeException('private-token');
    $this->mock(RequestItemsTable::class)->shouldReceive('parse')->once()->andThrow($error);
    Log::spy();
    $response = $this->actingAs($this->actor)->postJson(route('request-drafts.import-items', [$draft, $file]), ['version' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    expect($response->getContent())->not->toContain('private-token');
    expect($draft->fresh()->version)->toBe(1)->and($draft->fresh()->payload['items'][0]['name'])->toBe('Keep');
    if (! $expected) {
        Log::shouldHaveReceived('warning')->once()->with('request.items_import_failed', ['exception_type' => RuntimeException::class, 'draft_id' => $draft->id]);
    }
})->with([true, false]);

test('supplier preview backend failure returns a safe validation error without inserting data', function () {
    $this->mock(SupplierTableImport::class)->shouldReceive('preview')->once()->andThrow(new RuntimeException('private-token'));
    Log::spy();
    $response = $this->actingAs($this->actor)->postJson(route('suppliers.import'), ['file' => UploadedFile::fake()->createWithContent('vendors.csv', "name\nVendor\n")])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    expect($response->getContent())->not->toContain('private-token')->and(Supplier::count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->with('supplier.import_failed', ['exception_type' => RuntimeException::class]);
});

test('delivery overview explains lock contention without storing transport details', function () {
    app(RequestEffects::class)->record($this->record, 'paid');
    $id = DB::table('request_effects')->value('id');
    $status = app(RequestDeliveryStatus::class);
    $status->failed('effect', $id, 1, 'pdf', new Illuminate\Contracts\Cache\LockTimeoutException('private-token'));
    $row = $status->overview()['deliveries']->items()[0];
    expect($row['failures'][0]['reason'])->toBe('Другая доставка ещё выполняется.')->and(json_encode($row))->not->toContain('private-token');
});

test('delivery overview labels pending business events', function (string $event, string $label) {
    app(RequestEffects::class)->record($this->record, $event);
    expect(app(RequestDeliveryStatus::class)->overview()['deliveries']->items()[0]['event'])->toBe($label);
})->with([
    ['route-paused:1', 'Приостановка маршрута'], ['payment-rejected:1', 'Отказ в оплате'], ['approver-added:1', 'Добавление согласующего'],
    ['rejected', 'Отклонение заявки'], ['revision_requested', 'Возврат на доработку'],
    ['converted', 'Передача снабжения на финансирование'], ['cancelled', 'Отмена заявки'],
]);

test('creation delivery distinguishes an unavailable approver from an eligible recipient', function (bool $eligible) {
    $this->record->update(['status' => 'pending_approval', 'expected_approval_level' => 1]);
    $approver = makeUserWithRole('approver', ['is_active' => $eligible]);
    $approver->projects()->attach($this->project);
    $this->record->approvals()->create(['approver_id' => $approver->id, 'level' => 1, 'status' => 'pending']);
    app(App\Services\RequestCreationNotifier::class)->schedule($this->record);
    $row = app(RequestDeliveryStatus::class)->overview()['deliveries']->items()[0];
    expect($row['state'])->toBe($eligible ? 'Ожидает первой попытки' : 'Согласующий недоступен. Проверьте маршрут заявки.');
})->with([true, false]);

test('explicit payment and rejection operations ignore unrelated status and promise fields', function (string $operation) {
    $tranche = $this->record->tranches()->create(['amount' => 100, 'status' => 'pending']);
    app(TrancheWorkflow::class)->update($this->actor, $this->record->id, $tranche->id, [
        'operation' => $operation, 'state_token' => $tranche->stateToken(), 'status' => 'pending', 'failure_reason' => 'Rejected reason',
        'promised_date' => today()->addDay()->toDateString(), 'reschedule_reason' => 'Ignore',
    ], telegramProof: $operation === 'payment' ? 'proof_file' : null);
    expect($tranche->fresh()->status)->toBe($operation === 'payment' ? 'paid' : 'failed')
        ->and($tranche->fresh()->promised_date)->toBeNull()->and(DB::table('tranche_deadline_changes')->count())->toBe(0);
})->with(['payment', 'rejection']);

test('legacy status edits cannot clear an existing payment rejection', function () {
    $tranche = $this->record->tranches()->create(['amount' => 100, 'status' => 'failed', 'failure_reason' => 'Keep rejection']);
    expect(fn () => app(TrancheWorkflow::class)->update($this->actor, $this->record->id, $tranche->id, ['status' => 'pending']))->toThrow(ValidationException::class);
    expect($tranche->fresh()->status)->toBe('failed')->and($tranche->fresh()->failure_reason)->toBe('Keep rejection');
});

test('Telegram supplier entry validates both typed and cached names before continuing', function (string $flow, bool $callback) {
    $actor = makeUserWithRole($flow === 'supply' ? 'supplier' : 'requester');
    $actor->projects()->attach($this->project);
    if ($flow === 'supply') {
        $this->record->update(['type' => 'supply', 'status' => 'pending_supply']);
    }
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog($flow);
    $invalid = str_repeat('x', 256);
    if ($flow === 'supply') {
        $dialog->requestId = $this->record->id;
        $dialog->revision = $this->record->revision;
        $dialog->supplierName = $invalid;
    } else {
        $dialog->supplier_name = $invalid;
    }
    dialogInput($dialog, $bot, $state, 'handleSupplier', $callback ? null : $invalid, $callback ? 'sup:new' : null);
    expect($dialog->recordedStep)->toBeNull()->and($state->messages)->not->toBeEmpty()->and(Supplier::count())->toBe(0);
})->with(['expense', 'supply'])->with([true, false]);

test('Telegram payment schedules refuse more than fifty tranches without erasing previous input', function (string $flow) {
    [$bot, $state] = flowBot($this->actor);
    $dialog = flowDialog($flow);
    $dialog->tranches = [['amount' => 10]];
    dialogInput($dialog, $bot, $state, 'handleTranchesCount', '51');
    expect($dialog->tranches)->toBe([['amount' => 10]])->and($dialog->recordedStep)->toBeNull()
        ->and(array_column($state->messages, 'text'))->toContain(__('bot.app_tranches_max', [], 'ru'));
})->with(['expense', 'supply']);

test('retrying a failed payment shows its reason and an infrastructure failure preserves the rejection', function () {
    $tranche = $this->record->tranches()->create(['amount' => 100, 'status' => 'failed', 'failure_reason' => 'Rejected by bank']);
    [$bot, $state] = flowBot($this->actor);
    $dialog = flowDialog('payment');
    $dialog->requestId = $this->record->id;
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'pay_tranche:'.$tranche->id);
    expect(implode(' ', array_column($state->messages, 'text')))->toContain('Rejected by bank');
    $this->mock(TrancheWorkflow::class)->shouldReceive('update')->once()->andThrow(new RuntimeException('private-token'));
    $state->document = new SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'payment_proof';
    $state->messages = [];
    Log::spy();
    $dialog->handleProof($bot);
    expect($tranche->fresh()->status)->toBe('failed')->and(implode(' ', array_column($state->messages, 'text')))
        ->toContain(__('bot.operation_unavailable', [], 'ru'))->not->toContain('private-token');
});

test('Telegram confirmed deletion preserves suppliers linked to request history', function () {
    $supplier = Supplier::create(['name' => 'Historical supplier']);
    $this->record->update(['supplier_id' => $supplier->id]);
    [$bot, $state] = flowBot($this->actor);
    $dialog = new class extends App\Telegram\Conversations\AdminPanel
    {
        public function manageSuppliers(SergiX44\Nutgram\Nutgram $bot) {}
    };
    $dialog->pendingSupplierDeletionId = $supplier->id;
    dialogInput($dialog, $bot, $state, 'handleSupplierAction', callback: 'sup_confirm:'.$supplier->id);
    expect($supplier->fresh())->not->toBeNull()->and($this->record->fresh()->supplier_id)->toBe($supplier->id)
        ->and($state->messages)->not->toBeEmpty();
});
