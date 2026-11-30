<?php

use App\Models\ApprovalRequest;
use App\Models\RequestDraft;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->withoutVite();
    $this->actor = makeUserWithRole('superadmin');
    $this->actingAs($this->actor);
});
it('cleans a new administrative signature when its database update fails', function () {
    $user = makeUserWithRole('requester');
    $id = $user->id;
    \App\Models\User::updating(function ($model) use ($id) {
        if ($model->id === $id && $model->isDirty('signature_path')) {
            throw new RuntimeException('Injected database failure');
        }
    });
    $this->post(route('users.signature.upload', $id), ['signature' => UploadedFile::fake()->image('signature.png')])->assertInternalServerError();
    expect(Storage::disk('local')->allFiles('signatures'))->toBeEmpty()->and($user->fresh()->signature_path)->toBeNull();
});
it('cleans an uploaded draft attachment after its metadata write fails', function () {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'payload' => ['type' => 'approval']]);
    \App\Models\RequestDraftFile::creating(fn () => throw new RuntimeException('Injected metadata failure'));
    $this->postJson(route('request-drafts.upload', $draft->id), ['version' => 1, 'file' => UploadedFile::fake()->image('photo.png')])->assertInternalServerError();
    expect(Storage::disk('local')->allFiles())->toBeEmpty()->and($draft->fresh()->version)->toBe(1);
});
it('retains an uploaded PDF when extraction fails and allows manual input', function () {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'payload' => ['type' => 'approval']]);
    Storage::disk('local')->put('attachments/invoice.pdf', 'broken PDF');
    $file = $draft->files()->create(['name' => 'invoice.pdf', 'path' => 'attachments/invoice.pdf', 'file_type' => 'pdf']);
    $this->mock(\App\Services\PdfImport\PaymentRequestPdfImportService::class)->shouldReceive('analyze')->once()->andThrow(new RuntimeException('Extractor unavailable'));
    $this->postJson(route('request-drafts.analyze', [$draft->id, $file->id]), ['version' => 1, 'file_id' => $file->id])->assertUnprocessable();
    expect(Storage::disk('local')->exists($file->path))->toBeTrue();
});
it('commits draft deletion even when physical cleanup raises a filesystem error', function () {
    $draft = RequestDraft::create(['id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'payload' => ['type' => 'approval']]);
    Storage::disk('local')->put('attachments/orphan.pdf', 'file');
    $draft->files()->create(['name' => 'orphan.pdf', 'path' => 'attachments/orphan.pdf', 'file_type' => 'pdf']);
    $real = Storage::disk('local');
    $disk = Mockery::mock($real)->makePartial();
    $disk->shouldReceive('delete')->once()->andThrow(\League\Flysystem\UnableToDeleteFile::atLocation('attachments/orphan.pdf'));
    Storage::set('local', $disk);
    $this->delete(route('request-drafts.destroy', $draft->id), ['version' => 1])->assertRedirect()->assertSessionHasNoErrors();
    expect(RequestDraft::find($draft->id))->toBeNull();
});
it('retains payment state when a failed transaction also fails to clean its uploaded proof', function () {
    $request = ApprovalRequest::create(['name' => 'Proof rollback', 'type' => 'approval', 'status' => 'approved', 'total_price' => 10, 'currency' => 'USD', 'transaction_type' => 'bank', 'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id]);
    $tranche = $request->tranches()->create(['amount' => 10, 'status' => 'pending']);
    $this->mock(\App\Services\RequestEffects::class)->shouldReceive('record')->andThrow(new RuntimeException('Injected outbox failure'));
    $real = Storage::disk('local');
    $disk = Mockery::mock($real)->makePartial();
    $disk->shouldReceive('delete')->once()->andThrow(\League\Flysystem\UnableToDeleteFile::atLocation('payment_proofs'));
    Storage::set('local', $disk);
    expect(fn () => app(\App\Services\TrancheWorkflow::class)->update($this->actor, $request->id, $tranche->id, ['status' => 'paid'], UploadedFile::fake()->create('proof.pdf', 1, 'application/pdf')))->toThrow(RuntimeException::class, 'Injected outbox failure');
    expect($tranche->fresh()->status)->toBe('pending');
});
it('keeps a defensive supply export guard if its query collaborator returns a financial request', function () {
    $request = ApprovalRequest::create(['name' => 'Financial', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id]);
    $this->mock(\App\Services\SupplyWorkflow::class)->shouldReceive('query')->once()->andReturn(ApprovalRequest::query());
    $this->get(route('supply.requests.export-items',$request->id))->assertForbidden();
});
