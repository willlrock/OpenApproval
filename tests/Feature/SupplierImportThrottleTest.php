<?php

use App\Models\ApprovalRequest;
use App\Models\Supplier;
use App\Services\SupplierTableImport;
use Illuminate\Http\UploadedFile;

test('supplier preview parsing has a per-account budget independent of confirmation and resets after its window', function () {
    seedRoles();
    $first = makeUserWithRole('admin');
    $second = makeUserWithRole('supplier');
    $importer = Mockery::mock(SupplierTableImport::class)->makePartial();
    $importer->shouldReceive('preview')->times(7)->andReturn(['accepted' => [], 'skipped' => [], 'total' => 0]);
    app()->instance(SupplierTableImport::class, $importer);
    $upload = fn () => ['file' => UploadedFile::fake()->createWithContent('suppliers.csv', "name,inn\nSynthetic,123\n")];
    $this->actingAs($first);

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $response = $this->postJson(route('suppliers.import'), $upload())->assertOk()
            ->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', (string) (4 - $attempt));
        $token ??= $response->json('token');
    }
    // A rejected request never reaches the expensive parser or creates records.
    $this->postJson(route('suppliers.import'), $upload())->assertStatus(429)
        ->assertHeader('X-RateLimit-Remaining', '0')->assertHeader('Retry-After');
    expect(Supplier::count())->toBe(0)->and(ApprovalRequest::count())->toBe(0);

    $this->postJson(route('suppliers.import-confirm'), ['token' => $token])->assertOk()
        ->assertJsonPath('imported', 0)->assertHeader('X-RateLimit-Limit', '20');
    $this->actingAs($second)->postJson(route('suppliers.import'), $upload())->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '4');

    $this->travel(61)->seconds();
    $this->actingAs($first)->postJson(route('suppliers.import'), $upload())->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '4');
});
