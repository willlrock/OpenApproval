<?php

use App\Models\Supplier;
use App\Services\SupplierDirectory;
use App\Services\SupplierTableImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('supplier resolver folds Cyrillic and Unicode spaces while preserving existing details', function () {
    $supplier = Supplier::create(['name' => 'Ромашка ООО', 'inn' => '0001 23', 'description' => 'Original', 'is_active' => false]);
    $before = $supplier->fresh()->getAttributes();
    $resolved = app(SupplierDirectory::class)->resolve([
        'name' => "\tРОМАШКА\u{00A0}\u{202F}ООО\n", 'inn' => '000123',
        'description' => 'Do not overwrite', 'is_active' => true,
    ]);

    expect($resolved->id)->toBe($supplier->id)
        ->and($resolved->inn)->toBe('000123')
        ->and($supplier->fresh()->getAttributes())->toBe($before)
        ->and(Supplier::count())->toBe(1);
});

test('every model write rejects an existing canonical name or nonempty tax identity', function (string $method, array $data, string $field) {
    Supplier::create(['name' => 'Ромашка', 'inn' => '001234']);
    $other = $method === 'update' ? Supplier::create(['name' => 'Independent', 'inn' => '0099']) : null;
    $before = Supplier::orderBy('id')->get()->toArray();
    try {
        match ($method) {
            'create' => Supplier::create($data),
            'quiet' => (new Supplier($data))->saveQuietly(),
            'update' => $other->update($data),
        };
        $this->fail('Expected duplicate refusal');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey($field);
    }
    expect(Supplier::orderBy('id')->get()->toArray())->toBe($before);
})->with([
    ['create', ['name' => 'РОМАШКА'], 'name'],
    ['quiet', ['name' => 'ромашка'], 'name'],
    ['update', ['name' => " ромашка\u{00A0}"], 'name'],
    ['create', ['name' => 'Another', 'inn' => '00 1234'], 'inn'],
    ['quiet', ['name' => 'Another', 'inn' => '001234'], 'inn'],
    ['update', ['inn' => '001234'], 'inn'],
]);

test('empty tax IDs are optional and tax identity keeps leading zeros and letter case parity', function () {
    Supplier::create(['name' => 'One', 'inn' => null]);
    Supplier::create(['name' => 'Two', 'inn' => " \u{00A0}"]);
    $third = Supplier::create(['name' => 'Three', 'inn' => '00 AB 12']);
    expect($third->fresh()->inn)->toBe('00AB12')
        ->and(Supplier::whereNull('inn')->count())->toBe(2);
    expect(fn () => Supplier::create(['name' => 'Four', 'inn' => '00ab12']))->toThrow(ValidationException::class);
    $zero = app(SupplierDirectory::class)->resolve(['name' => 'Zero identifier', 'inn' => '0']);
    expect($zero->inn)->toBe('0');
    expect(fn () => app(SupplierDirectory::class)->resolve(['name' => 'Different zero', 'inn' => '0']))->toThrow(ValidationException::class);
    $third->update(['description' => 'Metadata only']);
    expect($third->fresh()->description)->toBe('Metadata only');
});

test('Telegram supplier creation refuses ambiguous legacy identities without advancing or mutating state', function (string $kind, bool $callback) {
    $actor = makeUserWithRole($kind === 'expense' ? 'requester' : 'supplier', ['lang' => 'en']);
    $project = makeProject('Ambiguous legacy supplier selection');
    $actor->projects()->attach($project);
    $legacyRows = [
        ['name' => 'Ромашка ООО', 'inn' => '001'],
        ['name' => 'РОМАШКА ООО', 'inn' => '002'],
    ];
    $before = [];
    if ($callback) {
        DB::table('suppliers')->insert($legacyRows);
        $before = Supplier::orderBy('id')->get()->toArray();
    } else {
        // A legacy SQL writer can commit after the empty search result and
        // before resolution. The creation guard must still refuse ambiguity.
        DB::listen(function ($query) use ($legacyRows, &$before) {
            if ($before === [] && str_contains($query->sql, 'LIKE')) {
                DB::table('suppliers')->insert($legacyRows);
                $before = Supplier::orderBy('id')->get()->toArray();
            }
        });
    }
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog($kind === 'convert' ? 'supply' : $kind);
    if ($kind === 'convert') {
        $request = \App\Models\ApprovalRequest::create([
            'type' => 'supply', 'status' => 'pending_supply', 'project_id' => $project->id,
            'applicant_id' => makeUserWithRole('requester')->id, 'revision' => 1,
            'name' => 'Supplier selection fixture', 'currency' => 'UZS', 'total_price' => 0,
        ]);
        $requestBefore = $request->fresh()->getAttributes();
        $dialog->requestId = $request->id;
        $dialog->revision = 1;
    } else {
        $dialog->supplier_name = 'Ромашка ООО';
    }
    \Illuminate\Support\Facades\Log::spy();
    dialogInput($dialog, $bot, $state, 'handleSupplier', $callback ? null : 'Ромашка   ООО', $callback ? 'sup:new' : null);
    expect(Supplier::orderBy('id')->get()->toArray())->toBe($before)
        ->and($state->messages)->toHaveCount(1)
        ->and($state->messages[0]['text'])->toBe(__('bot.supplier_identity_conflict', [], 'en'));
    if ($kind === 'expense') {
        expect($dialog->supplier_id)->toBeNull()->and($dialog->deadlineDate)->toBeNull();
    } else {
        expect($dialog->supplierId)->toBeNull()->and($dialog->deadlineDate)->toBeNull()
            ->and($request->fresh()->getAttributes())->toBe($requestBefore);
    }
    \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');
})->with([['expense', true], ['expense', false], ['convert', false]]);

test('resolver refuses conflicting name and tax details instead of merging records', function (array $input) {
    $first = Supplier::create(['name' => 'Ромашка', 'inn' => '001']);
    Supplier::create(['name' => 'Другой', 'inn' => '002']);
    $before = Supplier::orderBy('id')->get()->toArray();
    expect(fn () => app(SupplierDirectory::class)->resolve($input))->toThrow(ValidationException::class);
    expect(Supplier::orderBy('id')->get()->toArray())->toBe($before)
        ->and($first->fresh()->inn)->toBe('001');
})->with([
    [['name' => 'РОМАШКА', 'inn' => '999']],
    [['name' => 'Unknown name', 'inn' => '001']],
    [['name' => 'РОМАШКА', 'inn' => '002']],
]);

test('supplier creation never changes existing metadata and an explicit ID edit can change a unique tax ID', function () {
    $directory = app(SupplierDirectory::class);
    $first = $directory->resolve(['name' => 'Ромашка', 'inn' => '001', 'description' => 'Original']);
    $directory->resolve(['name' => 'РОМАШКА']);
    expect($first->fresh()->inn)->toBe('001');
    expect(fn () => $directory->resolve(['name' => 'РОМАШКА', 'inn' => '003']))->toThrow(ValidationException::class);
    $this->actingAs(makeUserWithRole('superadmin'))->putJson(route('suppliers.update', $first), ['name' => 'Ромашка', 'inn' => '003', 'description' => 'Original'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($first->fresh()->name)->toBe('Ромашка')
        ->and($first->fresh()->inn)->toBe('003')
        ->and($first->fresh()->description)->toBe('Original');
    Supplier::create(['name' => 'Other', 'inn' => '004']);
    expect(fn () => $directory->resolve(['name' => 'ромашка', 'inn' => '004']))->toThrow(ValidationException::class);
});

test('Telegram add supplier refuses conflicting details without rewriting an existing record', function () {
    $supplier = Supplier::create(['name' => 'Ромашка', 'inn' => '001', 'description' => 'Historical details']);
    $before = $supplier->fresh()->getAttributes();
    [$bot, $state] = flowBot(makeUserWithRole('superadmin', ['lang' => 'en']));
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleAddSupplier', 'РОМАШКА, 999');
    expect($supplier->fresh()->getAttributes())->toBe($before)
        ->and(Supplier::count())->toBe(1)
        ->and($state->messages)->toHaveCount(1)
        ->and($state->messages[0]['text'])->toBe(__('bot.supplier_identity_conflict', [], 'en'));
});

test('Telegram supplier creation preserves a literal zero tax ID on creation and case variant reuse', function () {
    [$bot, $state] = flowBot(makeUserWithRole('superadmin'));
    $dialog = flowDialog('admin');
    dialogInput($dialog, $bot, $state, 'handleAddSupplier', 'Zero Supplier, 0');
    $first = Supplier::sole();
    expect($first->inn)->toBe('0');
    $before = $first->getAttributes();
    dialogInput($dialog, $bot, $state, 'handleAddSupplier', 'ZERO SUPPLIER, 0');
    dialogInput($dialog, $bot, $state, 'handleAddSupplier', 'zero supplier');
    expect(Supplier::count())->toBe(1)->and($first->fresh()->getAttributes())->toBe($before);
});

test('model uniqueness remains active inside the import batch fast path', function (bool $duplicateName) {
    expect(fn () => app(SupplierDirectory::class)->importBatch(function () use ($duplicateName) {
        Supplier::create(['name' => 'One', 'inn' => '001']);
        Supplier::create(['name' => $duplicateName ? 'ONE' : 'Another', 'inn' => $duplicateName ? null : '001']);
    }))->toThrow(ValidationException::class);
    expect(Supplier::count())->toBe(0);
})->with([true, false]);

test('legacy duplicates remain intact but ambiguous automatic resolution is refused', function (bool $sameName) {
    DB::table('suppliers')->insert([
        ['name' => 'Ромашка', 'inn' => '001'],
        ['name' => $sameName ? 'РОМАШКА' : 'Другое имя', 'inn' => $sameName ? '002' : '001'],
    ]);
    $before = Supplier::orderBy('id')->get()->toArray();
    expect(fn () => app(SupplierDirectory::class)->resolve(['name' => 'ромашка', 'inn' => $sameName ? null : '001']))->toThrow(ValidationException::class);
    expect(Supplier::orderBy('id')->get()->toArray())->toBe($before);
    $first = Supplier::orderBy('id')->first();
    $first->update(['description' => 'Explicit metadata repair']);
    expect(Supplier::count())->toBe(2)->and($first->fresh()->description)->toBe('Explicit metadata repair');
})->with([true, false]);

test('supplier imports apply the same name and tax identities to existing and in-file duplicates', function () {
    Supplier::create(['name' => 'Ромашка ООО', 'inn' => '000123']);
    $plan = app(SupplierTableImport::class)->plan([
        ['name' => "РОМАШКА\u{00A0}ООО", 'inn' => 'other'],
        ['name' => 'Other name', 'inn' => '000 123'],
        ['name' => 'Accepted', 'inn' => '000456'],
        ['name' => 'Different name', 'inn' => '000456'],
        ['name' => 'accepted', 'inn' => null],
        ['name' => 'No tax one', 'inn' => null],
        ['name' => 'No tax two', 'inn' => null],
    ]);
    expect($plan['accepted'])->toHaveCount(3)->and($plan['skipped'])->toHaveCount(4);
    app(SupplierTableImport::class)->apply($plan['accepted']);
    expect(Supplier::count())->toBe(4)
        ->and(Supplier::where('name', 'Accepted')->sole()->inn)->toBe('000456');
});

test('atomic supplier import preserves model events resets failed batch state and scans identity only once', function () {
    $dispatcher = Supplier::getEventDispatcher();
    Supplier::setEventDispatcher(clone $dispatcher);
    Supplier::creating(function (Supplier $supplier) {
        if ($supplier->name === 'Second') {
            throw new RuntimeException('Injected import failure');
        }
    });
    try {
        expect(fn () => app(SupplierTableImport::class)->apply([['name' => 'First'], ['name' => 'Second']]))
            ->toThrow(RuntimeException::class, 'Injected import failure');
        expect(Supplier::count())->toBe(0);
    } finally {
        Supplier::setEventDispatcher($dispatcher);
    }
    $selects = 0;
    DB::listen(function ($query) use (&$selects) {
        if (str_contains($query->sql, 'from "suppliers"') && str_starts_with($query->sql, 'select') && ! str_contains($query->sql, 'count(')) {
            $selects++;
        }
    });
    $rows = array_map(fn ($number) => ['name' => 'Batch '.$number, 'inn' => '00'.$number], range(1, 25));
    $result = app(SupplierTableImport::class)->apply($rows);
    expect($result['accepted'])->toHaveCount(25)->and($selects)->toBe(1);
    Supplier::create(['name' => 'First']);
    expect(Supplier::count())->toBe(26);
});

test('supplier HTTP writes consistently reject duplicate tax IDs and conflicting reuse', function () {
    $actor = makeUserWithRole('superadmin');
    $this->actingAs($actor);
    $first = Supplier::create(['name' => 'Ромашка', 'inn' => '000123']);
    $this->postJson(route('supply.suppliers.store'), ['name' => 'РОМАШКА', 'inn' => '000123'])->assertOk()->assertJsonPath('id', $first->id);
    $this->postJson(route('suppliers.store'), ['name' => 'Other', 'inn' => '000123'])->assertUnprocessable()->assertJsonValidationErrors('inn');
    $this->postJson(route('supply.suppliers.store'), ['name' => 'РОМАШКА', 'inn' => '999'])->assertUnprocessable()->assertJsonValidationErrors('inn');
    $other = Supplier::create(['name' => 'Another', 'inn' => null]);
    $this->putJson(route('suppliers.update', $other), ['name' => 'Another', 'inn' => '000123'])->assertUnprocessable()->assertJsonValidationErrors('inn');
    expect(Supplier::count())->toBe(2)->and($other->fresh()->inn)->toBeNull();
});

test('PDF proposal lookup is canonical read only and permits a unique tax identity alias', function () {
    $supplier = Supplier::create(['name' => 'Ромашка ООО', 'inn' => '000123', 'description' => 'Original']);
    $before = $supplier->fresh()->getAttributes();
    $directory = app(SupplierDirectory::class);
    expect($directory->findForProposal(['name' => "РОМАШКА\u{00A0}ООО"])->id)->toBe($supplier->id)
        ->and($directory->findForProposal(['name' => 'Different legal spelling', 'inn' => '000 123'])->id)->toBe($supplier->id)
        ->and($directory->findForProposal(['inn' => '000123'])->id)->toBe($supplier->id)
        ->and($directory->findForProposal(['name' => 'Unknown', 'inn' => '999']))->toBeNull()
        ->and($supplier->fresh()->getAttributes())->toBe($before)
        ->and(Supplier::count())->toBe(1);
});

test('PDF proposal lookup refuses conflicting identities rather than selecting an arbitrary record', function (string $kind) {
    if ($kind === 'legacy-name' || $kind === 'legacy-tax') {
        DB::table('suppliers')->insert([
            ['name' => 'Ромашка', 'inn' => '001'],
            ['name' => $kind === 'legacy-name' ? 'РОМАШКА' : 'Other', 'inn' => $kind === 'legacy-tax' ? '001' : '002'],
        ]);
        $input = ['name' => 'ромашка', 'inn' => $kind === 'legacy-tax' ? '001' : null];
    } elseif ($kind === 'missing-tax') {
        Supplier::create(['name' => 'Ромашка', 'inn' => null]);
        $input = ['name' => 'ромашка', 'inn' => '001'];
    } else {
        Supplier::create(['name' => 'Ромашка', 'inn' => '001']);
        Supplier::create(['name' => 'Other', 'inn' => '002']);
        $input = ['name' => 'ромашка', 'inn' => $kind === 'split' ? '002' : '999'];
    }
    $before = Supplier::orderBy('id')->get()->toArray();
    expect(fn () => app(SupplierDirectory::class)->findForProposal($input))->toThrow(ValidationException::class);
    expect(Supplier::orderBy('id')->get()->toArray())->toBe($before);
})->with(['legacy-name', 'legacy-tax', 'split', 'conflicting-tax', 'missing-tax']);

test('ambiguous PDF supplier returns the user to explicit selection without directory or request writes', function (bool $missingTax) {
    $actor = makeUserWithRole('requester', ['lang' => 'en']);
    $project = makeProject('PDF supplier identities');
    $actor->projects()->attach($project);
    DB::table('suppliers')->insert($missingTax ? [['name' => 'First', 'inn' => null]] : [['name' => 'First', 'inn' => '001'], ['name' => 'Second', 'inn' => '001']]);
    $directoryBefore = Supplier::orderBy('id')->get()->toArray();
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog('expense');
    $dialog->start($bot, 'pdf');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'ambiguous-supplier-pdf';
    $state->document->file_name = 'invoice.pdf';
    $state->document->mime_type = 'application/pdf';
    $path = tempnam(sys_get_temp_dir(), 'supplier-pdf-');
    file_put_contents($path, '%PDF synthetic');
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('temporaryCopy')->once()->andReturn($path);
    $parsed = new \App\Services\PdfImport\ParsedPaymentRequest('Invoice', '1', null, 100, 100, 'UZS', null, [], [], [], []);
    $this->mock(\App\Services\PdfImport\PaymentRequestPdfImportService::class)->shouldReceive('analyze')->once()->andReturn([
        'parsed' => $parsed, 'match' => ['project' => $project, 'supplier_party' => ['name' => 'First', 'inn' => '001']],
    ]);
    \Illuminate\Support\Facades\Log::spy();
    dialogInput($dialog, $bot, $state, 'handlePdfUpload');
    expect(is_file($path))->toBeFalse()
        ->and($dialog->recordedStep)->toBe('handleProject')
        ->and($dialog->supplier_id)->toBeNull()
        ->and($dialog->items)->toBeEmpty()
        ->and(Supplier::orderBy('id')->get()->toArray())->toBe($directoryBefore)
        ->and(\App\Models\ApprovalRequest::count())->toBe(0)
        ->and(array_column($state->messages, 'text'))->toContain(__('bot.supplier_identity_conflict', [], 'en'));
    \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');
})->with([false, true]);
