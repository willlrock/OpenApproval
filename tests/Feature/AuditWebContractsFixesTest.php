<?php

use App\Models\ApprovalRequest;
use App\Models\RequestDraft;
use App\Services\ManagementDocumentService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    fakeBot();
    Storage::fake('local');
    $this->author = makeUserWithRole('requester', ['signature_path' => 'signatures/author.png']);
    $this->signer = makeUserWithRole('approver', ['signature_path' => 'signatures/signer.png']);
    Storage::disk('local')->put('signatures/author.png', 'signature');
    Storage::disk('local')->put('signatures/signer.png', 'signature');
    $this->project = makeProject('Independent web operation limits');
    $this->author->projects()->attach($this->project);
    $this->signer->projects()->attach($this->project);
    $this->draft = RequestDraft::create([
        'id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'payload' => [],
    ]);
    Storage::disk('local')->put('attachments/source.docx', 'docx');
    $file = $this->draft->files()->create(['name' => 'source.docx', 'path' => 'attachments/source.docx', 'file_type' => 'docx']);
    $this->draft->update(['payload' => [
        'type' => 'management_document', 'title' => 'Проверка лимитов', 'project_id' => $this->project->id,
        'document_kind' => 'order', 'effective_date_mode' => 'approval_date', 'effective_date' => '',
        'approvers' => [$this->signer->id], 'source_file_id' => $file->id,
    ]]);
    $this->actingAs($this->author);
});

test('supplier lookups do not consume the document preview budget and the preview limit remains enforced', function () {
    $service = Mockery::mock(ManagementDocumentService::class)->makePartial();
    $service->shouldReceive('createPreview')->times(5)->andReturnUsing(function () {
        Storage::disk('local')->put('management_documents/preview.pdf', '%PDF-1.4');

        return 'management_documents/preview.pdf';
    });
    app()->instance(ManagementDocumentService::class, $service);

    for ($lookup = 0; $lookup < 5; $lookup++) {
        $this->getJson(route('request-drafts.suppliers', [$this->draft, 'q' => 'Supplier '.$lookup]))
            ->assertOk()->assertHeader('X-RateLimit-Limit', '120')
            ->assertHeader('X-RateLimit-Remaining', (string) (119 - $lookup));
    }

    for ($preview = 0; $preview < 5; $preview++) {
        $this->postJson(route('management-drafts.preview', $this->draft), ['version' => 1])
            ->assertOk()->assertHeader('X-RateLimit-Limit', '5')
            ->assertHeader('X-RateLimit-Remaining', (string) (4 - $preview));
    }
    $this->postJson(route('management-drafts.preview', $this->draft), ['version' => 1])
        ->assertStatus(429)->assertHeader('X-RateLimit-Remaining', '0');
    $this->getJson(route('request-drafts.suppliers', $this->draft))
        ->assertOk()->assertHeader('X-RateLimit-Remaining', '114');
    expect($this->draft->fresh()->submitted_request_id)->toBeNull();
});

test('a rejected stale delete preserves the object and returns a server error for the open confirmation', function () {
    $request = ApprovalRequest::create([
        'applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'rejected', 'name' => 'Stale delete confirmation',
        'currency' => 'UZS', 'total_price' => 100,
    ]);
    $request->update(['status' => 'approved']);

    $this->from(route('requests.detail', $request))->delete(route('requests.delete', $request))
        ->assertRedirect(route('requests.detail', $request))->assertSessionHasErrors('error');

    expect($request->fresh()->status)->toBe('approved')
        ->and($request->fresh()->deleted_at)->toBeNull();
});
