<?php

use App\Models\Supplier;
use App\Services\SupplierIdentityConstraints;
use App\Support\SupplierIdentitySql;
use App\Support\SupplierRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    seedRoles();
});

test('supplier search applies canonical whitespace and case to both the query and legacy stored values', function (string $term, string $field) {
    $id = DB::table('suppliers')->insertGetId(['name' => "  ООО\u{00A0}\u{202F}РоМашКа\tСервис  ", 'inn' => "00\u{00A0}Ab\t12"]);
    Supplier::create(['name' => 'Unrelated', 'inn' => '9999']);
    $before = DB::table('suppliers')->orderBy('id')->get();
    expect(Supplier::search($term)->pluck('id')->all())->toBe([$id])
        ->and(DB::table('suppliers')->orderBy('id')->get())->toEqual($before);
})->with([
    ['ООО   ромашка', 'name'], ["ооо\u{3000}ромашка", 'name'], ['РОМАШКА сервис', 'name'],
    ['00 AB 12', 'inn'], ["00\u{202F}ab12", 'inn'], ['ab1', 'inn'],
]);

test('supplier SQL identity matches PHP for supported Unicode whitespace and basic Cyrillic Latin case', function () {
    $spaces = [9, 10, 11, 12, 13, 32, 133, 160, 5760, ...range(8192, 8202), 8232, 8233, 8239, 8287, 12288];
    foreach ($spaces as $position => $point) {
        $space = mb_chr($point);
        DB::table('suppliers')->insert(['name' => "$space РОМАШКА$space$space ООО $position $space", 'inn' => "$space 00$space Ab$space $position $space"]);
    }
    $connection = DB::connection();
    foreach (DB::table('suppliers')->select(['name', 'inn'])->selectRaw(SupplierIdentitySql::expression($connection).' AS name_key, '.SupplierIdentitySql::expression($connection, true).' AS inn_key')->get() as $row) {
        expect($row->name_key)->toBe(SupplierRules::nameKey($row->name))
            ->and($row->inn_key)->toBe(SupplierRules::innKey($row->inn));
    }
});

test('supplier identity report is read only and reports colliding IDs without exporting names or tax details', function () {
    $ids = [];
    foreach ([['Ромашка ООО', '00AB1'], [" РОМАШКА\u{00A0}ООО ", '00ab1'], ['Other', null], ['Independent', ' ']] as [$name, $inn]) {
        $ids[] = DB::table('suppliers')->insertGetId(compact('name', 'inn'));
    }
    $before = DB::table('suppliers')->orderBy('id')->get();
    expect(app(SupplierIdentityConstraints::class)->report())->toBe([
        'rows' => 4, 'collisions' => [['field' => 'name', 'ids' => [$ids[0], $ids[1]]], ['field' => 'inn', 'ids' => [$ids[0], $ids[1]]]],
        'normalization_mismatches' => [],
    ]);
    $this->artisan('suppliers:identity-check')->assertExitCode(1);
    expect(DB::table('suppliers')->orderBy('id')->get())->toEqual($before);
});

test('supplier identity check succeeds without writes on a clean directory', function () {
    Supplier::create(['name' => 'Clean', 'inn' => '000']);
    $before = Supplier::sole()->getAttributes();
    $this->artisan('suppliers:identity-check')->assertExitCode(0);
    expect(Supplier::sole()->getAttributes())->toBe($before);
});

test('supplier identity installer refuses unsupported SQLite without writes', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite refusal only.');
    }
    $this->artisan('suppliers:identity-check --install')->expectsOutputToContain('requires PostgreSQL')->assertExitCode(1);
    expect(Supplier::count())->toBe(0);
});

test('supplier identity check logs an unexpected failure without exposing its message', function () {
    $this->mock(SupplierIdentityConstraints::class)->shouldReceive('report')->once()->andThrow(new RuntimeException('sensitive-query-fixture'));
    Log::spy();
    $this->artisan('suppliers:identity-check')->expectsOutputToContain('check database access')->doesntExpectOutputToContain('sensitive-query-fixture')->assertExitCode(1);
    Log::shouldHaveReceived('error')->once()->with('Supplier identity check failed', ['exception_class' => RuntimeException::class, 'install' => false]);
});

test('PostgreSQL supplier indexes reject bulk SQL duplicates while retaining nullable and empty tax identities', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Actual PostgreSQL constraints only.');
    }
    $id = DB::table('suppliers')->insertGetId(['name' => 'Ромашка ООО', 'inn' => '00AB1']);
    $before = DB::table('suppliers')->where('id', $id)->first();
    $this->artisan('suppliers:identity-check --install')->assertExitCode(0);
    foreach ([['name' => " РОМАШКА\u{00A0}ООО ", 'inn' => '999'], ['name' => 'Other', 'inn' => "00\u{202F}ab1"]] as $duplicate) {
        expect(fn () => DB::transaction(fn () => DB::table('suppliers')->insert($duplicate)))->toThrow(QueryException::class);
    }
    $second = DB::table('suppliers')->insertGetId(['name' => 'Another', 'inn' => '02']);
    expect(fn () => DB::transaction(fn () => DB::table('suppliers')->where('id', $second)->update(['inn' => '00ab1'])))->toThrow(QueryException::class);
    DB::table('suppliers')->insert([['name' => 'Empty one', 'inn' => null], ['name' => 'Empty two', 'inn' => ' '], ['name' => 'Empty three', 'inn' => '']]);
    expect(Supplier::count())->toBe(5)
        ->and(DB::table('suppliers')->where('id', $id)->first())->toEqual($before);
    $this->artisan('suppliers:identity-check --install')->expectsOutputToContain('target index name already exists')->assertExitCode(1);
});

test('PostgreSQL supplier installer refuses collisions atomically', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL installation only.');
    }
    DB::table('suppliers')->insert([['name' => 'One', 'inn' => '01'], ['name' => 'ONE', 'inn' => '01']]);
    $before = DB::table('suppliers')->orderBy('id')->get();
    $this->artisan('suppliers:identity-check --install')->expectsOutputToContain('resolve the IDs')->assertExitCode(1);
    expect(DB::selectOne('SELECT to_regclass(?) AS name', [SupplierIdentityConstraints::NAME_INDEX])->name)->toBeNull()
        ->and(DB::selectOne('SELECT to_regclass(?) AS name', [SupplierIdentityConstraints::INN_INDEX])->name)->toBeNull()
        ->and(DB::table('suppliers')->orderBy('id')->get())->toEqual($before);
});

test('PostgreSQL supplier installer does not trust an existing tax index name or leave a partial name index', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL installation only.');
    }
    DB::statement('CREATE INDEX '.SupplierIdentityConstraints::INN_INDEX.' ON suppliers (id)');
    $this->artisan('suppliers:identity-check --install')->expectsOutputToContain('target index name already exists')->assertExitCode(1);
    expect(DB::selectOne('SELECT to_regclass(?) AS name', [SupplierIdentityConstraints::NAME_INDEX])->name)->toBeNull();
});

test('database Unicode normalization differences are reported and refuse installation without writes', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL locale mismatch only.');
    }
    $id = DB::table('suppliers')->insertGetId(['name' => "\u{0130}", 'inn' => null]);
    $before = DB::table('suppliers')->where('id', $id)->first();
    $report = app(SupplierIdentityConstraints::class)->report();
    expect($report['normalization_mismatches'])->toBe([['id' => $id, 'field' => 'name']]);
    $this->artisan('suppliers:identity-check --install')->expectsOutputToContain('resolve the IDs')->assertExitCode(1);
    expect(DB::table('suppliers')->where('id', $id)->first())->toEqual($before);
});
