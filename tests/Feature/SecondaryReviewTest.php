<?php

use App\Exports\RequestItemsExport;
use App\Exports\TranchesExport;
use App\Models\ApprovalRequest;
use App\Models\RequestDraft;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DirectoryDeletion;
use App\Services\RequestItemsTable;
use App\Services\SupplierTableImport;
use App\Services\TelegramOperationErrors;
use App\Services\TelegramPaymentSchedule;
use App\Services\UserAdministration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    seedRoles();
    fakeBot();
    $this->withoutVite();
    $this->super = makeUserWithRole('superadmin', ['password' => 'known-password']);
    $this->admin = makeUserWithRole('admin', ['password' => 'known-password']);
});

function reviewTable(string $text, Closure $action): mixed
{
    $path = tempnam(sys_get_temp_dir(), 'table-review-');
    file_put_contents($path, $text);
    try {
        return $action($path);
    } finally {
        unlink($path);
    }
}

test('administrators cannot issue or change credentials of another administrator', function () {
    $target = makeUserWithRole('admin');
    $this->actingAs($this->admin)->putJson(route('users.update', $target), ['full_name' => 'Changed', 'title' => 'Changed'])->assertForbidden();
    expect($target->fresh()->password)->toBeNull();
    $this->putJson(route('users.update', $target), ['full_name' => 'Changed'])->assertRedirect();
    expect($target->fresh())->full_name->toBe('Changed')->password->toBeNull();
    expect(fn () => app(UserAdministration::class)->update($this->admin, $target->id, ['password_change_required' => false]))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('unknown roles fail validation and missing credentials are issued only once', function () {
    $target = makeUserWithRole('requester');
    $this->actingAs($this->super)->putJson(route('users.update', $target), ['role' => 'misspelled-role'])->assertUnprocessable()->assertJsonValidationErrors('role');
    [$updated, $password] = app(UserAdministration::class)->updateWithMissingCredential($this->super, $target->id, []);
    expect($password)->toBeString()->and(Hash::check($password, $updated->password))->toBeTrue()->and($updated->password_change_required)->toBeTrue();
    [, $second] = app(UserAdministration::class)->updateWithMissingCredential($this->super, $target->id, []);
    expect($second)->toBeNull()->and($target->fresh()->password)->toBe($updated->password);
});

test('table parser supports local Excel delimiters and preserves decimal values and leading zeros', function (string $delimiter) {
    reviewTable(implode($delimiter, ['name', 'quantity', 'price'])."\n".implode($delimiter, ['Pipe', '1', '0.29'])."\n", function ($path) {
        $items = app(RequestItemsTable::class)->parse($path, 'items.csv');
        expect($items[0]['total_price'])->toEqual(0.29);
    });
})->with([',', ';', "\t"]);

test('table parser validates the entire file and rejects invalid rows with their physical number', function (string $bad) {
    reviewTable("name;quantity;price\nGood;1;10\n$bad\n", function ($path) {
        try {
            app(RequestItemsTable::class)->parse($path, 'items.csv');
            test()->fail('Invalid table accepted');
        } catch (ValidationException $error) {
            expect(implode(' ', $error->errors()['file']))->toContain('3');
        }
    });
})->with(['Negative;1;-1', 'Quantity;0;1', 'Precision;1;1.001', 'Precision;0.0001;1', str_repeat('x', 256).';1;1']);

test('table row limits include existing bot items and untrusted internal headers are ignored', function () {
    reviewTable("name;quantity;price;_row\nGood;1;1;999\nSecond;1;1;999\n", function ($path) {
        expect(fn () => app(RequestItemsTable::class)->parse($path, 'items.csv', false, 1))->toThrow(ValidationException::class);
    });
    reviewTable("name;quantity;price\n".str_repeat("Item;1;1\n", 101), function ($path) {
        expect(fn () => app(RequestItemsTable::class)->parse($path, 'items.csv'))->toThrow(ValidationException::class);
    });
    reviewTable("name;name\nOne;Two\n", function ($path) {
        expect(fn () => app(RequestItemsTable::class)->parse($path, 'items.csv'))->toThrow(ValidationException::class);
    });
});

test('supplier import case folds Unicode duplicates and rechecks the directory at confirmation', function () {
    Supplier::create(['name' => 'РОМАШКА']);
    $service = app(SupplierTableImport::class);
    $plan = reviewTable("name;inn\nромашка;00123\nNew;00012\nnew;123\n", fn ($path) => $service->preview($path, 'suppliers.csv'));
    expect($plan['accepted'])->toHaveCount(1)->and($plan['skipped'])->toHaveCount(2)->and(Supplier::count())->toBe(1)
        ->and($plan['accepted'][0]['inn'])->toBe('00012');
    Supplier::create(['name' => 'NEW']);
    expect($service->apply($plan['accepted'])['accepted'])->toBeEmpty()->and(Supplier::count())->toBe(2);
});

test('formatted numeric INNs preserve zero padding while imprecise long Excel numbers are skipped', function () {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([['name', 'inn'], ['Padded', 123], ['Unsafe', 1234567890123456]]);
    $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('000000');
    $path = tempnam(sys_get_temp_dir(), 'xlsx-review-');
    try {
        (new Xlsx($book))->save($path);
        $plan = app(SupplierTableImport::class)->preview($path, 'suppliers.xlsx');
        expect($plan['accepted'][0]['inn'])->toBe('000123')->and($plan['skipped'])->toHaveCount(1);
    } finally {
        unlink($path);
        $book->disconnectWorksheets();
    }
});

test('supplier import is transactional when a later insert fails', function () {
    $dispatcher = Supplier::getEventDispatcher();
    Supplier::setEventDispatcher(clone $dispatcher);
    $listener = function (Supplier $supplier) {
        if ($supplier->name === 'Second') {
            throw new RuntimeException('Insert failed');
        }
    };
    Supplier::creating($listener);
    try {
        expect(fn () => app(SupplierTableImport::class)->apply([['name' => 'First'], ['name' => 'Second']]))->toThrow(RuntimeException::class);
        expect(Supplier::count())->toBe(0);
    } finally {
        Supplier::setEventDispatcher($dispatcher);
    }
});

test('import tokens belong to their creator and repeat confirmation does not insert twice', function () {
    $upload = Illuminate\Http\UploadedFile::fake()->createWithContent('vendors.csv', "name;inn\nVendor;0001\n");
    $preview = $this->actingAs($this->super)->postJson(route('suppliers.import'), ['file' => $upload])->assertOk()->json();
    expect(Supplier::count())->toBe(0);
    $this->actingAs($this->admin)->postJson(route('suppliers.import-confirm'), ['token' => $preview['token']])->assertNotFound();
    $this->actingAs($this->super)->postJson(route('suppliers.import-confirm'), ['token' => $preview['token']])->assertOk()->assertJsonPath('imported', 1);
    $this->postJson(route('suppliers.import-confirm'), ['token' => $preview['token']])->assertOk()->assertJsonPath('imported', 1);
    expect(Supplier::count())->toBe(1);
});

test('web item import previews without overwriting a draft and enforces ownership and version', function () {
    Storage::fake('local');
    $draft = RequestDraft::create(['id' => (string) Illuminate\Support\Str::uuid(), 'user_id' => $this->super->id, 'version' => 1, 'payload' => ['type' => 'approval', 'items' => [['name' => 'Existing']]]]);
    Storage::disk('local')->put('review/items.csv', "name;quantity;price\nNew;2;3.50\n");
    $file = $draft->files()->create(['name' => 'items.csv', 'path' => 'review/items.csv', 'file_type' => 'document']);
    $url = route('request-drafts.import-items', [$draft, $file->id]);
    $this->actingAs($this->admin)->postJson($url, ['version' => 1])->assertNotFound();
    $this->actingAs($this->super)->postJson($url, ['version' => 2])->assertConflict();
    $this->postJson($url, ['version' => 1])->assertOk()->assertJsonPath('items.0.total_price', 7);
    expect($draft->fresh()->payload['items'][0]['name'])->toBe('Existing')->and($draft->fresh()->version)->toBe(1);
});

test('export binders keep formula-like user text as text regardless of the column', function () {
    $book = new Spreadsheet;
    foreach ([new TranchesExport($this->super), new RequestItemsExport(new ApprovalRequest)] as $export) {
        foreach (['=1+1', '+SUM(A1)', '-1+2', '@test', '00123'] as $index => $text) {
            $cell = $book->getActiveSheet()->getCell([1, $index + 1]);
            $export->bindValue($cell, $text);
            expect($cell->getDataType())->toBe(DataType::TYPE_STRING)->and($cell->getValue())->toBe($text);
        }
    }
    $book->disconnectWorksheets();
});

test('export indexes are per export and zero prices remain visible', function () {
    $item = (object) ['name' => 'Free', 'description' => null, 'quantity' => 1, 'price_per_unit' => 0, 'total_price' => 0];
    $one = new RequestItemsExport(new ApprovalRequest);
    expect($one->map($item))->toBe([1, 'Free', '', 1.0, 0.0, 0.0]);
    expect((new RequestItemsExport(new ApprovalRequest))->map($item)[0])->toBe(1);
});

test('generated Excel preserves safe text, numeric amounts and zero cells', function () {
    $request = new ApprovalRequest;
    $request->setRelation('items', collect([
        new App\Models\RequestItem(['name' => '=1+1', 'quantity' => 2, 'price_per_unit' => 0, 'total_price' => 0]),
        new App\Models\RequestItem(['name' => '00123', 'quantity' => 3, 'price_per_unit' => 4.5, 'total_price' => 13.5]),
    ]));
    $contents = Maatwebsite\Excel\Facades\Excel::raw(new RequestItemsExport($request), Maatwebsite\Excel\Excel::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'export-review-');
    file_put_contents($path, $contents);
    try {
        PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder);
        $book = PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        expect($sheet->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING)
            ->and($sheet->getCell('B2')->getValue())->toBe('=1+1')
            ->and($sheet->getCell('B3')->getValue())->toBe('00123')
            ->and($sheet->getCell('E2')->getValue())->toEqual(0)
            ->and($sheet->getCell('E2')->getDataType())->toBe(DataType::TYPE_NUMERIC)
            ->and($sheet->getCell('F3')->getValue())->toEqual(13.5);
        $book->disconnectWorksheets();
    } finally {
        unlink($path);
    }
});

test('financial export checks current actor approval rather than a cached user', function () {
    $export = new TranchesExport($this->super);
    User::whereKey($this->super->id)->update(['is_active' => false]);
    expect(fn () => $export->query())->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('percentage schedules allocate the last rounding cent and manual discrepancies stay invalid', function () {
    $schedule = app(TelegramPaymentSchedule::class);
    $rows = [];
    for ($i = 0; $i < 3; $i++) {
        $rows[] = $schedule->amount('33,33%', 100, $rows, $i === 2);
    }
    expect(array_column($rows, 'amount'))->toBe([33.33, 33.33, 33.34])->and($schedule->matches(100, $rows))->toBeTrue()
        ->and($schedule->matches(100, [['amount' => 99.99]]))->toBeFalse();
    expect(fn () => $schedule->amount('-1', 100, [], true))->toThrow(ValidationException::class);
    expect(fn () => $schedule->amount('1.001', 100, [], true))->toThrow(ValidationException::class);
});

test('both Telegram dialogs keep earlier tranches when the final amount mismatches', function () {
    $bot = Mockery::mock(SergiX44\Nutgram\Nutgram::class);
    $message = new SergiX44\Nutgram\Telegram\Types\Message\Message;
    $message->text = 'Last payment';
    $bot->shouldReceive('message')->andReturn($message);
    $bot->shouldReceive('userId')->andReturn($this->super->telegram_id);
    $bot->shouldReceive('sendMessage')->twice();
    $create = new class extends App\Telegram\Conversations\CreateApprovalRequest
    {
        public bool $retry = false;

        protected function askNextTranche(SergiX44\Nutgram\Nutgram $bot)
        {
            $this->retry = true;
        }

        protected function sendConversationMessage(SergiX44\Nutgram\Nutgram $bot, string $text, mixed ...$options): void
        {
            $bot->sendMessage($text);
        }
    };
    $convert = new class extends App\Telegram\Conversations\ConvertSupplyRequest
    {
        public bool $retry = false;

        protected function askNextTranche(SergiX44\Nutgram\Nutgram $bot)
        {
            $this->retry = true;
        }

        protected function pendingRequest(SergiX44\Nutgram\Nutgram $bot): ?ApprovalRequest
        {
            $request = new ApprovalRequest;
            $request->setRelation('items', collect([(object) ['total_price' => 100]]));

            return $request;
        }
    };
    $create->items = [['total_price' => 100]];
    foreach ([$create, $convert] as $dialog) {
        $dialog->totalTranches = 2;
        $dialog->tranches = [['amount' => 50, 'due_date' => '2026-11-01']];
        $dialog->currentTrancheVal = 49.99;
        $dialog->currentTrancheDate = '2026-11-02';
        $dialog->handleTrancheComment($bot);
        expect($dialog->tranches)->toHaveCount(1)->and($dialog->tranches[0]['amount'])->toBe(50)->and($dialog->retry)->toBeTrue();
    }
});

test('Telegram payment screen escapes project HTML and labels failed tranches as retries in English', function () {
    $this->super->update(['lang' => 'en']);
    $request = new ApprovalRequest(['supplier_name' => 'A & B', 'total_price' => 100, 'currency' => 'UZS']);
    $request->id = 1;
    $request->setRelation('project', new App\Models\Project(['name' => '<Project & name>']));
    $request->setRelation('tranches', collect([new App\Models\RequestTranche(['amount' => 100, 'status' => 'failed'])]));
    $bot = Mockery::mock(SergiX44\Nutgram\Nutgram::class);
    $bot->shouldReceive('userId')->andReturn($this->super->telegram_id);
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function (...$args) {
        expect($args[0])->toContain('&lt;Project &amp; name&gt;')->not->toContain('<Project & name>');
        $keyboard = collect($args)->first(fn ($argument) => $argument instanceof SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup);
        expect(json_encode($keyboard))->toContain('Retry');
    });
    $dialog = new class extends App\Telegram\Conversations\ManagePayment
    {
        protected function next(string $step, mixed $type = null): static
        {
            return $this;
        }

        public function screen(SergiX44\Nutgram\Nutgram $bot, ApprovalRequest $request): void
        {
            $this->showTranches($bot, $request);
        }
    };
    $dialog->screen($bot, $request);
});

test('Telegram supplier deletion requires confirmation and cancellation invalidates it', function () {
    $supplier = Supplier::create(['name' => 'Confirm me']);
    $callback = new SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
    $callback->data = 'sup_del:'.$supplier->id;
    $bot = Mockery::mock(SergiX44\Nutgram\Nutgram::class);
    $bot->shouldReceive('userId')->andReturn($this->super->telegram_id);
    $bot->shouldReceive('isCallbackQuery')->andReturn(true);
    $bot->shouldReceive('callbackQuery')->andReturn($callback);
    $bot->shouldReceive('answerCallbackQuery');
    $bot->shouldReceive('sendMessage')->once();
    $dialog = new class extends App\Telegram\Conversations\AdminPanel
    {
        public function start(SergiX44\Nutgram\Nutgram $bot) {}

        public function manageSuppliers(SergiX44\Nutgram\Nutgram $bot) {}
    };
    $dialog->handleSupplierAction($bot);
    expect($supplier->fresh())->not->toBeNull()->and($dialog->pendingSupplierDeletionId)->toBe($supplier->id);
    $callback->data = 'sup_del:back';
    $dialog->handleSupplierAction($bot);
    expect($dialog->pendingSupplierDeletionId)->toBeNull();
    $callback->data = 'sup_confirm:'.$supplier->id;
    $dialog->handleSupplierAction($bot);
    expect($supplier->fresh())->not->toBeNull();
});

test('distributed login attempts share the canonical phone limit', function () {
    $user = User::factory()->create(['phone' => '+998900001234']);
    for ($i = 1; $i <= 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson(route('login.store'), ['phone' => $i % 2 ? '+998 (90) 000-12-34' : '998900001234', 'password' => 'incorrect'])->assertUnprocessable();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])->postJson(route('login.store'), ['phone' => $user->phone, 'password' => 'incorrect'])->assertStatus(429);
});

test('supplier deletion protects live and restorable request history and rechecks actor access', function () {
    $supplier = Supplier::create(['name' => 'Historical']);
    $request = ApprovalRequest::create(['name' => 'History', 'applicant_id' => $this->super->id, 'project_id' => makeProject()->id, 'supplier_id' => $supplier->id, 'type' => 'approval', 'status' => 'pending_approval', 'currency' => 'UZS']);
    $request->delete();
    expect(fn () => app(DirectoryDeletion::class)->supplier($supplier->id, $this->super))->toThrow(ValidationException::class);
    $unused = Supplier::create(['name' => 'Unused']);
    User::whereKey($this->admin->id)->update(['is_active' => false]);
    expect(fn () => app(DirectoryDeletion::class)->supplier($unused->id, $this->admin))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    app(DirectoryDeletion::class)->supplier($unused->id, $this->super);
    expect(Supplier::whereKey($unused->id)->exists())->toBeFalse()->and($supplier->fresh())->not->toBeNull();
});

test('user searches treat SQL wildcard characters literally and fold Cyrillic', function () {
    $exact = makeUserWithRole('requester', ['full_name' => 'ИВАН 100%_done!']);
    makeUserWithRole('requester', ['full_name' => 'Иван 100xZdone']);
    expect(User::search('иван 100%_')->pluck('id')->all())->toBe([$exact->id]);
});

test('unexpected telegram failures have safe logs and a localized retry message', function () {
    Log::shouldReceive('error')->once()->with('telegram.operation_failed', Mockery::on(fn ($context) => $context['operation'] === 'review.operation' && ! str_contains(json_encode($context), 'secret-token')));
    $helper = app(TelegramOperationErrors::class);
    expect($helper->message(new RuntimeException('secret-token'), 'bot.operation_access_changed', 'en', 'review.operation'))
        ->toBe(__('bot.operation_unavailable', [], 'en'));
    expect($helper->expected(new RuntimeException))->toBeFalse()->and($helper->expected(ValidationException::withMessages(['field' => 'Bad value'])))->toBeTrue();
});

test('retention report only counts candidates and never modifies data or files', function () {
    Storage::fake('local');
    $name = 'telegram-cache/'.str_repeat('a', 64);
    Storage::disk('local')->put($name, 'cached content');
    touch(Storage::disk('local')->path($name), now()->subDays(40)->getTimestamp());
    DB::table('failed_jobs')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Review', 'failed_at' => now()->subDays(40)]);
    $this->artisan('operations:retention-report')->expectsOutputToContain('1 files, 14 bytes')->expectsOutputToContain('Nothing deleted')->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(1)->and(Storage::disk('local')->get($name))->toBe('cached content');
});
