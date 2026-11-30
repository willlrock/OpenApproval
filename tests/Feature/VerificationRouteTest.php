<?php

use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\User;
use App\Services\DocumentPublication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();

    $this->project = Project::create(['name' => 'Verify Project']);
    $this->applicant = User::create([
        'telegram_id' => 400001,
        'full_name' => 'Verify User',
        'username' => 'verifyuser',
        'role_id' => \App\Models\Role::where('name', 'requester')->firstOrFail()->id,
        'account_status' => 'approved',
    ]);
    $this->assertDatabaseHas('users', [
        'telegram_id' => 400001,
        'full_name' => 'Verify User',
        'username' => 'verifyuser',
        'role_id' => \App\Models\Role::where('name', 'requester')->firstOrFail()->id,
        'account_status' => 'approved',
    ]);
    $this->request = ApprovalRequest::create([
        'type' => 'approval',
        'project_id' => $this->project->id,
        'applicant_id' => $this->applicant->id,
        'name' => 'Verify Test Request',
        'description' => 'Testing verification',
        'currency' => 'USD',
        'price_per_unit' => 250,
        'quantity' => 2,
        'total_price' => 500,
        'transaction_type' => 'bank',
        'supplier_name' => 'Test Supplier',
        'status' => 'approved',
        'expected_approval_level' => 1,
    ]);
});

test('verification route returns 200 with valid hash', function () {
    $this->request->forceFill(['created_at' => '2026-11-10 09:00:00', 'finalized_at' => '2026-11-15 16:30:00'])->save();
    $hash = sha1($this->request->id . $this->request->created_at . config('app.key'));

    $this->get("/verify/{$this->request->id}/{$hash}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Verify')
            ->has('request')
            ->where('verified', true)
            ->where('request.id', $this->request->id)
            ->where('request.name', 'Verify Test Request')
            ->where('request.status', 'approved')
            ->where('request.created_at', '10.11.2026 09:00')
            ->where('request.finalized_at', '15.11.2026 16:30')
            ->where('request.total_price', null)
            ->where('request.currency', null)
        );
});

test('verification route returns 403 with invalid hash', function () {
    $this->get("/verify/{$this->request->id}/invalidhash123")
        ->assertForbidden();
});

test('verification route returns 404 for non-existent request', function () {
    $hash = sha1('99999' . now() . config('app.key'));

    $this->get("/verify/99999/{$hash}")
        ->assertNotFound();
});

test('an issued QR preserves original names across key rotation and shows archive and revocation', function () {
    $this->request->forceFill(['created_at' => '2026-11-10 09:00:00', 'finalized_at' => '2026-11-15 16:30:00'])->save();
    $service = app(DocumentPublication::class);
    $first = $service->prepare($this->request);
    $service->publish($first, 'protocols/original.pdf');
    $this->request->update(['pdf_url' => 'protocols/original.pdf']);
    $url = route('verify', [$this->request->id, $first->code]);

    $this->applicant->update(['full_name' => 'Renamed']);
    $this->request->update(['finalized_at' => '2026-11-16 10:00:00']);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('N', 32))]);
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('request.applicant', 'Verify User')->where('request.publication_status', 'current')
        ->where('request.created_at', '10.11.2026 09:00')->where('request.finalized_at', '15.11.2026 16:30')
        ->where('request.total_price', null)->where('request.currency', null));

    $this->request->update(['pdf_url' => 'protocols/new.pdf']);
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('request.publication_status', 'archived'));

    $archive = route('requests.history-document', [$this->request->id, $first->id]);
    $storage = Storage::fake('local');
    $storage->put('protocols/original.pdf', '%PDF-1.4');
    $this->actingAs(makeUserWithRole('requester'))->get($archive)->assertNotFound();
    $this->actingAs($this->applicant)->get($archive)->assertDownload("document-{$this->request->id}-{$first->id}.pdf");
    $storage->delete('protocols/original.pdf');
    $this->get($archive)->assertNotFound();
    $revoke = route('requests.history-document.revoke', [$this->request->id, $first->id]);
    $this->actingAs(makeUserWithRole('admin'))->post($revoke, ['reason' => 'Invalid document'])->assertForbidden();
    $this->actingAs(makeUserWithRole('superadmin'))->post($revoke, ['reason' => 'Invalid document'])->assertRedirect();
    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('request.publication_status', 'revoked'));
});

test('older published snapshots keep their stored data and show the real creation date', function () {
    $this->request->forceFill(['created_at' => '2026-11-10 09:00:00', 'finalized_at' => '2026-11-16 10:00:00'])->save();
    $service = app(DocumentPublication::class);
    $publication = $service->prepare($this->request);
    $service->publish($publication, 'protocols/historical.pdf');
    $snapshot = json_decode($publication->snapshot, true, flags: JSON_THROW_ON_ERROR);
    unset($snapshot['finalized_at']);
    $snapshot['created_at'] = '15.11.2026 16:30';
    $snapshot['total_price'] = 500;
    $snapshot['currency'] = 'USD';
    DB::table('document_publications')->where('id', $publication->id)
        ->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);

    $this->get(route('verify', [$this->request->id, $publication->code]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('request.created_at', '10.11.2026 09:00')
            ->where('request.finalized_at', null)->where('request.total_price', null)->where('request.currency', null));

    $stored = DB::table('document_publications')->where('id', $publication->id)->value('snapshot');
    expect(json_decode($stored, true, flags: JSON_THROW_ON_ERROR))->toEqual($snapshot);
});

test('a legacy QR can verify with a configured previous key', function () {
    $previous = config('app.key');
    $hash = sha1($this->request->id.$this->request->created_at.$previous);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('N', 32)), 'app.previous_keys' => [$previous]]);
    $this->get(route('verify', [$this->request->id, $hash]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('request.legacy_verification', true));
});
