<?php

use App\Models\RequestDraft;
use App\Services\SupplyWorkflow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    fakeBot();
    Storage::fake('local');
    $this->author = makeUserWithRole('requester');
    $this->actingAs($this->author);
    $this->draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->author->id,
        'payload' => ['type' => 'management_document', 'title' => 'Приказ', 'source_file_id' => null]]);
});

test('a full management draft can delete an old upload and accept another DOCX', function () {
    for ($i = 0; $i < 20; $i++) {
        Storage::disk('local')->put('attachments/old-'.$i.'.docx', 'docx');
        $this->draft->files()->create(['name' => 'old-'.$i.'.docx', 'path' => 'attachments/old-'.$i.'.docx', 'file_type' => 'docx']);
    }
    $this->postJson(route('request-drafts.upload', $this->draft), ['version' => 1,
        'file' => UploadedFile::fake()->create('new.docx', 1, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])->assertUnprocessable();
    $old = $this->draft->files()->first();
    $this->deleteJson(route('request-drafts.remove-file', [$this->draft, $old->id]), ['version' => 1])
        ->assertOk()->assertJsonPath('version', 2)->assertJsonCount(19, 'files');
    $this->postJson(route('request-drafts.upload', $this->draft), ['version' => 2,
        'file' => UploadedFile::fake()->create('new.docx', 1, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])
        ->assertOk()->assertJsonPath('version', 3)->assertJsonCount(20, 'files');
    expect($this->draft->files()->where('name', 'new.docx')->exists())->toBeTrue();
});

test('deleting the selected management source clears it atomically and invalidates its preview', function () {
    Storage::disk('local')->put('attachments/source.docx', 'docx');
    Storage::disk('local')->put('management_documents/preview.pdf', '%PDF-1.4');
    $file = $this->draft->files()->create(['name' => 'source.docx', 'path' => 'attachments/source.docx', 'file_type' => 'docx']);
    $this->draft->update(['payload' => array_replace($this->draft->payload, ['source_file_id' => $file->id]),
        'preview_version' => 1, 'management_preview_path' => 'management_documents/preview.pdf']);
    $this->get(route('management-drafts.preview-file', $this->draft))->assertOk();
    $this->deleteJson(route('request-drafts.remove-file', [$this->draft, $file]), ['version' => 1])
        ->assertOk()->assertJsonPath('payload.source_file_id', null)->assertJsonPath('version', 2);
    expect($this->draft->fresh()->payload['source_file_id'])->toBeNull();
    $this->get(route('management-drafts.preview-file', $this->draft))->assertNotFound();
});

test('deleting another upload preserves the chosen source and existing ownership and version protections', function () {
    $chosen = $this->draft->files()->create(['name' => 'selected.docx', 'path' => '', 'file_type' => 'docx']);
    $old = $this->draft->files()->create(['name' => 'old.docx', 'path' => '', 'file_type' => 'docx']);
    $this->draft->update(['payload' => array_replace($this->draft->payload, ['source_file_id' => $chosen->id])]);
    $url = route('request-drafts.remove-file', [$this->draft, $old]);
    $this->actingAs(makeUserWithRole('requester'))->deleteJson($url, ['version' => 1])->assertNotFound();
    $this->actingAs($this->author)->deleteJson($url, ['version' => 9])->assertConflict();
    expect($this->draft->files()->count())->toBe(2);
    $this->deleteJson($url, ['version' => 1])->assertOk()->assertJsonPath('payload.source_file_id', $chosen->id);
    expect($this->draft->fresh()->payload['source_file_id'])->toBe($chosen->id);
});

test('schedule validation identifies the row and each invalid field in readable messages', function () {
    try {
        app(SupplyWorkflow::class)->convert(1, $this->author, [
            'revision' => 1, 'currency' => 'UZS', 'supplier_name' => 'Поставщик',
            'transaction_type' => 'bank', 'approvers' => [$this->author->id],
            'items' => [['id' => 1, 'quantity' => 1, 'price_per_unit' => 100]],
            'tranches' => [
                ['amount' => 60, 'due_date' => '2026-11-01'],
                ['amount' => 10000000000000, 'due_date' => 'not-a-date', 'comment' => str_repeat('я', 1001)],
            ],
        ]);
        $this->fail('Invalid payment schedule was accepted.');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKeys(['tranches.1.amount', 'tranches.1.due_date', 'tranches.1.comment'])
            ->and($error->errors()['tranches.1.amount'][0])->toContain('платежа 2')
            ->and($error->errors()['tranches.1.due_date'][0])->toBe('Укажите корректную дату платежа 2.')
            ->and($error->errors()['tranches.1.comment'][0])->toContain('к платежу 2', '1000 символов');
    }
});
