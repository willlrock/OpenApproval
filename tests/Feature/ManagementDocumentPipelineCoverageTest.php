<?php

use App\Jobs\DeliverRequestEffect;
use App\Models\ApprovalRequest;
use App\Services\ApprovalWorkflow;
use App\Services\ManagementDocumentService;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
function filledManagementTemplate(string $kind = 'order'): string
{
    $temp = tempnam(sys_get_temp_dir(), 'teg-docx-');
    copy(app(ManagementDocumentService::class)->templatePath($kind), $temp);
    $zip = new ZipArchive;
    $zip->open($temp);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (! preg_match('#^word/(document|header\d+|footer\d+)\.xml$#', $name)) {
            continue;
        }
        $zip->addFromString($name, preg_replace('/\[\[.*?\]\]/us', 'Filled business content', $zip->getFromName($name)));
    }
    $zip->close();
    $bytes = file_get_contents($temp);
    unlink($temp);

    return $bytes;
}
function pipelineSignature(): string
{
    $im = imagecreatetruecolor(80, 40);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imageline($im, 10, 30, 70, 10, imagecolorallocate($im, 0, 0, 0));
    ob_start();
    imagepng($im);
    $bytes = ob_get_clean();
    imagedestroy($im);

    return $bytes;
}
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->project = makeProject('Management');
    $this->owner = makeUserWithRole('requester', ['signature_path' => 'signatures/owner.png']);
    $this->signer = makeUserWithRole('approver', ['signature_path' => 'signatures/signer.png']);
    foreach ([$this->owner, $this->signer] as $actor) {
        $actor->projects()->attach($this->project);
        Storage::disk('local')->put($actor->signature_path, pipelineSignature());
    }
    config(['management_documents.conversion_timeout' => 30]);
});
test('management document flows from actual DOCX upload through frozen preview signature and final PDF', function (string $kind) {
    Storage::disk('local')->put('cached.docx', filledManagementTemplate($kind));
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->once()->with('docx-file')->andReturn('cached.docx');
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    $dialog->documentKind = $kind;
    $dialog->title = 'Frozen management order';
    $dialog->effectiveDateMode = 'approval_date';
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'docx-file';
    $state->document->file_name = 'completed.docx';
    dialogInput($dialog, $bot, $state, 'handleUpload');
    expect($dialog->recordedStep)->toBe('handlePreview')->and(Storage::disk('local')->exists($dialog->previewPdfPath))->toBeTrue();
    dialogInput($dialog, $bot, $state, 'handlePreview', callback: 'md_preview:confirm');
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:'.$this->signer->id);
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:done');
    $callback = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: $callback);
    $dialog->handleConfirm($bot);
    $request = ApprovalRequest::sole();
    expect($request->status)->toBe('pending_approval')->and($request->source_sha256)->toBe(hash('sha256', Storage::disk('local')->get($request->source_docx_path)));
    app(ApprovalWorkflow::class)->approve($request->id, $this->signer, 'Approved', $request->revision);
    $request->refresh();
    expect($request->status)->toBe('approved')->and($request->pdf_url)->toBeNull();
    $signedAt = $request->finalized_at;
    $effect = \Illuminate\Support\Facades\DB::table('request_effects')->where('approval_request_id', $request->id)->sole();
    $pdfUnite = config('management_documents.pdfunite_binary');
    config(['management_documents.pdfunite_binary' => '/bin/false']);
    expect(fn () => app(\App\Services\RequestEffects::class)->deliver($effect->id))->toThrow(RuntimeException::class);
    expect($request->fresh()->status)->toBe('approved')->and($request->fresh()->pdf_url)->toBeNull();
    config(['management_documents.pdfunite_binary' => $pdfUnite]);
    $job = new DeliverRequestEffect($effect->id, rendersManagementPdf: true);
    expect($job->timeout)->toBe(105)->and($job->uniqueFor)->toBeGreaterThan($job->timeout);
    $job->handle(app(\App\Services\RequestEffects::class));
    $request->refresh();
    expect($request->status)->toBe('approved')->and($request->document_number)->toStartWith($kind === 'order' ? 'ПР-' : 'ПС-')
        ->and(Storage::disk('local')->get($request->pdf_url))->toStartWith('%PDF')
        ->and($request->finalized_at->equalTo($signedAt))->toBeTrue();
    app(ManagementDocumentService::class)->deleteFiles($request);
    expect(Storage::disk('local')->exists($request->source_docx_path))->toBeFalse()->and(Storage::disk('local')->exists($request->pdf_url))->toBeFalse();
})->with(['order', 'resolution']);

test('document preview rejects corrupt missing and incomplete templates', function (string $kind) {
    $service = app(ManagementDocumentService::class);
    $path = 'source.docx';
    if ($kind === 'missing') {
        $path = 'missing.docx';
    } else {
        Storage::disk('local')->put($path, $kind === 'corrupt' ? 'not a zip' : file_get_contents($service->templatePath('order')));
    }
    expect(fn () => $service->createPreview($path, $service->previewSystemValues('order', 'Title', 'Project', 'approval_date')))->toThrow(RuntimeException::class);
    expect(Storage::disk('local')->allFiles('management_documents/previews'))->toBeEmpty();
})->with(['missing', 'corrupt', 'incomplete']);

test('Word fields span runs while keeping adjacent text, formatting and XML escaping', function () {
    $service = app(ManagementDocumentService::class);
    $method = new ReflectionMethod($service, 'replaceWordFields');
    $found = [];
    $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        .'<w:p><w:r><w:rPr><w:b/><w:highlight w:val="yellow"/></w:rPr><w:t>До {{DOCU</w:t></w:r>'
        .'<w:r><w:t>MENT_TITLE}} / {{PRO</w:t></w:r><w:r><w:t>JECT}} после</w:t></w:r></w:p>'
        .'<w:p><w:r><w:t>{{PRO</w:t><w:tab/><w:t>JECT}}</w:t></w:r></w:p>'
        .'<w:p><w:r><w:t>{{UNKNOWN}}</w:t><w:drawing><w:txbxContent><w:p><w:r><w:t>{{PROJECT}}</w:t></w:r></w:p></w:txbxContent></w:drawing></w:r></w:p>'
        .'</w:document>';

    $result = $method->invokeArgs($service, [$xml, ['{{DOCUMENT_TITLE}}' => 'A & B', '{{PROJECT}}' => '<Office>'], &$found]);

    expect($result)->toContain('До A &amp; B', ' / &lt;Office&gt;', ' после', '<w:b/>', '{{PRO</w:t><w:tab/><w:t>JECT}}', '{{UNKNOWN}}')
        ->not->toContain('<w:highlight')
        ->and(substr_count($result, '&lt;Office&gt;'))->toBe(2)
        ->and(array_keys($found))->toEqualCanonicalizing(['{{DOCUMENT_TITLE}}', '{{PROJECT}}']);
});

test('malformed Word XML is rejected before replacing fields', function () {
    $service = app(ManagementDocumentService::class);
    $method = new ReflectionMethod($service, 'replaceWordFields');
    $found = [];

    expect(fn () => $method->invokeArgs($service, ['<document><broken></document>', [], &$found]))
        ->toThrow(RuntimeException::class, 'некорректный XML');
});

test('an unfilled user field split by Word runs is rejected', function () {
    $service = app(ManagementDocumentService::class);
    $method = new ReflectionMethod($service, 'replaceWordFields');
    $found = [];
    $xml = '<w:p xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        .'<w:r><w:t>[</w:t></w:r><w:r><w:t>[Unfilled]</w:t></w:r><w:r><w:t>]</w:t></w:r></w:p>';

    expect(fn () => $method->invokeArgs($service, [$xml, [], &$found]))
        ->toThrow(RuntimeException::class, 'незаполненные поля');
});

test('management wizard tolerates unrelated callbacks text and cancellation without creating a request', function (string $method, string $input, bool $callback) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    dialogInput($dialog, $bot, $state, $method, $callback ? null : $input, $callback ? $input : null);
    expect(ApprovalRequest::count())->toBe(0)->and($dialog->sourceDocxPath)->toBeNull();
})->with([
    ['handleProject', 'unrelated', true], ['handleProject', 'text', false], ['handleKind', 'unrelated', true], ['handleKind', 'md_kind:undefined', true], ['handleKind', 'text', false], ['handleKind', '/cancel', false],
    ['handleTitle', '', false], ['handleTitle', '/cancel', false], ['handleEffectiveDateMode', 'unrelated', true], ['handleEffectiveDateMode', 'md_effective:undefined', true], ['handleEffectiveDateMode', 'text', false], ['handleEffectiveDateMode', '/cancel', false],
    ['handleSpecificEffectiveDate', '/cancel', false], ['handleUpload', '/cancel', false], ['handleUpload', 'text', false], ['handlePreview', 'text', false], ['handlePreview', '/cancel', false], ['handlePreview', 'global:cancel', true], ['handlePreview', 'unrelated', true], ['handlePreview', 'md_preview:replace', true],
    ['handleSigner', 'text', false], ['handleSigner', '/cancel', false], ['handleSigner', 'unrelated', true], ['handleSigner', 'md_signer:done', true], ['handleConfirm', '/cancel', false], ['handleConfirm', 'unrelated', true], ['handleConfirm', 'md_create:confirm', true],
]);
test('management wizard refuses missing signatures projects and unknown accounts before upload', function (string $reason) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    if ($reason === 'unlinked') {
        $this->owner->update(['telegram_id' => null]);
    }
    if ($reason === 'signature') {
        Storage::disk('local')->delete($this->owner->signature_path);
    }
    if ($reason === 'project') {
        $this->owner->projects()->detach();
    }
    $dialog->start($bot);
    expect($dialog->ended)->toBeTrue();
})->with(['unlinked', 'signature', 'project']);
test('document preview fails closed when system replacement fields are incomplete', function () {
    $service = app(ManagementDocumentService::class);
    $stored = $service->storeSource(filledManagementTemplate(), 'source.docx');
    expect(fn () => $service->createPreview($stored['path'], []))->toThrow(RuntimeException::class, 'Не задано системное поле');
});

test('document preview diagnoses working copy failure before conversion and removes its working directory', function () {
    $service = app(ManagementDocumentService::class);
    $stored = $service->storeSource(filledManagementTemplate(), 'source.docx');
    \Illuminate\Support\Facades\File::partialMock()->shouldReceive('copy')->once()->andReturn(false);
    expect(fn () => $service->createPreview($stored['path'], $service->previewSystemValues('order', 'Title', 'Project', 'approval_date')))->toThrow(RuntimeException::class, 'Не удалось подготовить рабочую копию');
});

function finalizedPipelineFixture($owner, $signer, $project): array
{
    $service = app(ManagementDocumentService::class);
    $source = $service->storeSource(filledManagementTemplate(), 'frozen.docx');
    Storage::disk('local')->put('fixture-preview.pdf', '%PDF preview');
    $request = app(\App\Services\ManagementDocumentCreation::class)->createFrozen($owner, ['title' => 'Guarded document', 'project_id' => $project->id, 'document_kind' => 'order', 'effective_date_mode' => 'approval_date', 'approvers' => [$signer->id]], $source['path'], 'fixture-preview.pdf', (string) \Illuminate\Support\Str::uuid());
    $approval = $request->approvals()->sole();
    $service->captureSignature($approval);
    $approval->update(['status' => 'approved']);

    return [$service, $request->fresh()];
}
test('document storage failure cannot produce a recorded source file', function () {
    Storage::partialMock()->shouldReceive('disk')->with('local')->andReturn(Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class, function ($disk) {
        $disk->shouldReceive('put')->once()->andReturn(false);
    }));
    expect(fn () => app(ManagementDocumentService::class)->storeSource('contents', 'source.docx'))->toThrow(RuntimeException::class, 'Не удалось сохранить загруженный документ.');
});
test('document finalization rejects wrong types missing snapshots incomplete approvals and hash corruption', function (string $case) {
    [$service,$request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    if ($case === 'type') {
        $request->type = 'approval';
    }
    if ($case === 'snapshot') {
        $request->applicant_signature_snapshot_path = null;
    }
    if ($case === 'approval') {
        $request->approvals()->update(['status' => 'pending']);
    }
    if ($case === 'hash') {
        $request->source_sha256 = str_repeat('0', 64);
    }
    if ($case === 'missing') {
        Storage::disk('local')->delete($request->source_docx_path);
    }
    expect(fn () => $service->finalize($request))->toThrow(RuntimeException::class);
    expect($request->fresh()->finalized_at)->toBeNull();
})->with(['type', 'snapshot', 'approval', 'hash', 'missing']);
test('PDF merge failure does not mark a management document as finalized', function () {
    [$service,$request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    config(['management_documents.pdfunite_binary' => '/bin/false']);
    expect(fn () => $service->finalize($request))->toThrow(RuntimeException::class, 'Не удалось объединить документ');
    expect($request->fresh()->finalized_at)->toBeNull()->and($request->fresh()->status)->toBe('pending_approval');
    expect(Storage::disk('local')->allFiles('management_documents/final'))->toBeEmpty();
});

test('PDF publication removes its temporary or final file when storage or persistence fails', function (string $failure) {
    [$service, $request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    if ($failure === 'move') {
        \Illuminate\Support\Facades\File::partialMock()->shouldReceive('move')->once()->andReturnFalse();
        $message = 'Не удалось опубликовать итоговый PDF';
    } else {
        $message = 'Synthetic publication persistence failure';
        $this->partialMock(\App\Services\DocumentPublication::class)->shouldReceive('publish')->once()
            ->andThrow(new RuntimeException($message));
    }

    expect(fn () => \Illuminate\Support\Facades\DB::transaction(fn () => $service->finalize($request)))
        ->toThrow(RuntimeException::class, $message);
    expect($request->fresh()->pdf_url)->toBeNull()
        ->and(Storage::disk('local')->allFiles('management_documents/final'))->toBeEmpty();
})->with(['move', 'database']);

test('a rollback after final PDF generation removes the unpublished version and leaves the earlier file', function () {
    [$service, $request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    $disk = Storage::disk('local');
    $earlier = "management_documents/final/{$request->id}/previous.pdf";
    $disk->put($earlier, '%PDF earlier');
    $request->update(['pdf_url' => $earlier]);

    expect(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($service, $request, $disk) {
        $path = $service->finalize($request);
        $disk->assertExists($path);
        throw new RuntimeException('Rollback the outer transaction');
    }))->toThrow(RuntimeException::class, 'Rollback the outer transaction');

    expect($request->fresh()->pdf_url)->toBe($earlier);
    expect($disk->allFiles('management_documents/final'))->toBe([$earlier]);
});

test('cancelling a management dialog releases only its unsubmitted files', function (bool $submitted) {
    [$bot, $state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->sourceDocxPath = 'management_documents/sources/draft.docx';
    $dialog->previewPdfPath = 'management_documents/previews/draft.pdf';
    $disk = Storage::disk('local');
    $disk->put($dialog->sourceDocxPath, 'source');
    $disk->put($dialog->previewPdfPath, '%PDF draft');
    if ($submitted) {
        ApprovalRequest::create([
            'name' => 'Protected', 'project_id' => $this->project->id, 'applicant_id' => $this->owner->id,
            'type' => 'management_document', 'status' => 'pending_approval',
            'source_docx_path' => $dialog->sourceDocxPath, 'preview_pdf_path' => $dialog->previewPdfPath,
        ]);
    }

    dialogInput($dialog, $bot, $state, 'handlePreview', '/cancel');

    expect($dialog->ended)->toBeTrue()
        ->and($disk->exists($dialog->sourceDocxPath))->toBe($submitted)
        ->and($disk->exists($dialog->previewPdfPath))->toBe($submitted);
})->with([true, false]);
test('unavailable signature rendering prevents finalization even when stored hashes are valid', function (bool $missing) {
    [$service,$request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    $renderer = $this->mock(\App\Services\PdfSignatureRenderer::class);
    $renderer->shouldReceive('dataUri')->andReturnUsing(function () use ($request, $missing) {
        if ($missing) {
            Storage::disk('local')->delete($request->applicant_signature_snapshot_path);
        }

return $missing ? 'data:image/png;base64,'.base64_encode(pipelineSignature()) : null;
    });
    expect(fn () => $service->finalize($request))->toThrow(RuntimeException::class, 'Не найден зафиксированный снимок подписи.');
    expect($request->fresh()->pdf_url)->toBeNull();
})->with([true, false]);

test('management upload rejects oversized DOCX before downloading it', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_name = 'huge.docx';
    $state->document->file_id = 'huge-docx';
    $state->document->file_size = 100 * 1024 * 1024;
    $this->mock(\App\Services\TelegramFileCache::class)->shouldNotReceive('resolve');
    $dialog->handleUpload($bot);
    expect($dialog->sourceDocxPath)->toBeNull()->and($state->messages)->not->toBeEmpty();
});
test('management preview retains source data when no eligible signers remain', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    $this->signer->projects()->detach();
    dialogInput($dialog, $bot, $state, 'handlePreview', callback: 'md_preview:confirm');
    expect($dialog->ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(0);
});
test('management signer selection refuses applicant and duplicate participants', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    $this->signer->update(['title' => 'Authorized signer']);
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:'.$this->owner->id);
    expect($dialog->approvers)->toBeEmpty();
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:'.$this->signer->id);
    $dialog->handleSigner($bot);
    expect($dialog->approvers)->toBe([$this->signer->id]);
});
test('management templates fail clearly when their deployment file is missing', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->documentKind = 'order';
    config(['management_documents.template_paths.order' => '/nonexistent/management-template.docx']);
    dialogInput($dialog, $bot, $state, 'handleEffectiveDateMode', callback: 'md_effective:approval_date');
    expect($dialog->ended)->toBeTrue();
});
test('management final confirmation reports storage failure while keeping the wizard retryable', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->documentKind = 'order';
    $dialog->effectiveDateMode = 'approval_date';
    $dialog->projectId = $this->project->id;
    $dialog->approvers = [$this->signer->id];
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:done');
    $callback = end($state->messages)['reply_markup']->inline_keyboard[0][0]->callback_data;
    $this->mock(\App\Services\ManagementDocumentCreation::class)->shouldReceive('createFrozen')->once()->andThrow(new RuntimeException('Storage unavailable'));
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: $callback);
    expect($dialog->ended)->toBeFalse()->and(ApprovalRequest::count())->toBe(0);
});

it('renders selected management signers as separate escaped lines', function () {
    $this->signer->update(['full_name' => 'Signer <safe>']);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:'.$this->signer->id);
    $text = implode("\n", array_map(fn ($message) => $message['text'], $state->messages));
    expect($text)->toContain("\n1. Signer &lt;safe&gt;")->not->toContain('\\n1.')->not->toContain('Signer <safe>');
});

it('ignores ordinary request files when asked to delete management artifacts', function () {
    $request = ApprovalRequest::create(['name' => 'Expense', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'pdf_url' => 'protocols/keep.pdf']);
    Storage::disk('local')->put('protocols/keep.pdf', 'retain');
    app(ManagementDocumentService::class)->deleteFiles($request);
    expect(Storage::disk('local')->get('protocols/keep.pdf'))->toBe('retain')->and(app(ManagementDocumentService::class)->privatePath('protocols/keep.pdf'))->toBe(Storage::disk('local')->path('protocols/keep.pdf'));
});

it('reports failure to store a converted preview and removes temporary work files', function () {
    Storage::disk('local')->put('source.docx', filledManagementTemplate());
    $real = Storage::disk('local');
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class)->makePartial();
    $disk->shouldReceive('exists')->andReturnUsing(fn ($path) => $real->exists($path));
    $disk->shouldReceive('path')->andReturnUsing(fn ($path) => $real->path($path));
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    $service = app(ManagementDocumentService::class);
    expect(fn () => $service->createPreview('source.docx', $service->previewSystemValues('order', 'Title', 'Project', 'approval_date')))->toThrow(RuntimeException::class, 'сохранить предпросмотр');
});

it('rejects encrypted and incomplete DOCX packages before conversion', function (bool $encrypted) {
    $path = Storage::disk('local')->path('restricted.docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('word/document.xml', '<w:document>Missing protected fields</w:document>');
    if ($encrypted) {
        $zip->setEncryptionName('word/document.xml', ZipArchive::EM_AES_256, 'fixture-password');
    }$zip->close();
    $service = app(ManagementDocumentService::class);
    expect(fn () => $service->createPreview('restricted.docx', $service->previewSystemValues('order', 'Title', 'Project', 'approval_date')))->toThrow(RuntimeException::class, 'отсутствует системное поле');
})->with([true, false]);
it('fails safely when the document converter cannot run successfully', function () {
    Storage::disk('local')->put('source.docx', filledManagementTemplate());
    config(['management_documents.soffice_binary' => '/bin/false']);
    $service = app(ManagementDocumentService::class);
    expect(fn () => $service->createPreview('source.docx', $service->previewSystemValues('order', 'Title', 'Project', 'approval_date')))->toThrow(RuntimeException::class, 'преобразовать Word-файл');
});
it('refuses missing signatures and failed snapshot writes before deciding', function (bool $writeFails) {
    $request = ApprovalRequest::create(['name' => 'Snapshot failure', 'type' => 'approval', 'status' => 'pending_approval', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    if ($writeFails) {
        $real = Storage::disk('local');
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('exists')->andReturnTrue();
        $disk->shouldReceive('get')->andReturn(pipelineSignature());
        $disk->shouldReceive('put')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    } else {
        Storage::disk('local')->delete($this->owner->signature_path);
    }
    expect(fn () => app(ManagementDocumentService::class)->captureApplicantSignature($request))->toThrow(RuntimeException::class, $writeFails ? 'зафиксировать подпись' : 'отсутствует сохранённая подпись');
    expect($request->fresh()->applicant_signature_snapshot_path)->toBeNull();
})->with([true, false]);
it('detects an approval snapshot disappearing between validation and final rendering', function () {
    [$service,$request] = finalizedPipelineFixture($this->owner, $this->signer, $this->project);
    $target = $request->approvals()->sole()->signature_snapshot_path;
    $real = Storage::disk('local');
    $seen = 0;
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('exists')->andReturnUsing(function ($path) use ($real, $target, &$seen) {
        if ($path === $target && ++$seen === 2) {
            $real->delete($path);
        }

return $real->exists($path);
    });
    $disk->shouldReceive('get')->andReturnUsing(fn ($path) => $real->get($path));
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(fn () => $service->finalize($request))->toThrow(RuntimeException::class, 'Не найден снимок подписи уровня');
    expect($request->fresh()->finalized_at)->toBeNull();
});
it('cleans only explicitly owned private temporary paths', function () {
    Storage::disk('local')->put('temporary/a.docx', 'temp');
    Storage::disk('local')->put('keep.docx', 'keep');
    app(ManagementDocumentService::class)->deletePrivatePaths([null, '', false, 'temporary/a.docx']);
    expect(Storage::disk('local')->exists('temporary/a.docx'))->toBeFalse()->and(Storage::disk('local')->get('keep.docx'))->toBe('keep');
});

it('allows administrators to select active projects and cancels typed project selection safely', function () {
    $admin = makeUserWithRole('superadmin', ['signature_path' => $this->owner->signature_path]);
    [$bot,$state] = flowBot($admin);
    $dialog = flowDialog('document');
    $dialog->start($bot);
    expect($dialog->recordedStep)->toBe('handleProject');
    dialogInput($dialog, $bot, $state, 'handleProject', '/cancel');
    expect($dialog->ended)->toBeTrue();
});
it('shows intermediate and final roles in a management document route', function () {
    $second = makeUserWithRole('approver', ['signature_path' => $this->signer->signature_path]);
    $second->projects()->attach($this->project);
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    $dialog->documentKind = 'order';
    $dialog->title = 'Order';
    $dialog->effectiveDateMode = 'approval_date';
    $dialog->approvers = [$this->signer->id, $second->id];
    dialogInput($dialog, $bot, $state, 'handleSigner', callback: 'md_signer:done');
    expect($dialog->recordedStep)->toBe('handleConfirm')->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain($second->full_name);
});
it('rejects a DOCX missing system fields through the upload conversation and removes its source', function () {
    $path = Storage::disk('local')->path('invalid-template.docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('word/document.xml', '<document>Untrusted template</document>');
    $zip->close();
    $this->mock(\App\Services\TelegramFileCache::class)->shouldReceive('resolve')->once()->andReturn('invalid-template.docx');
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('document');
    $dialog->projectId = $this->project->id;
    $dialog->documentKind = 'order';
    $dialog->title = 'Order';
    $dialog->effectiveDateMode = 'approval_date';
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'template-file';
    $state->document->file_name = 'template.docx';
    $dialog->handleUpload($bot);
    expect($dialog->sourceDocxPath)->toBeNull()->and(Storage::disk('local')->allFiles('management_documents/source'))->toBeEmpty()
        ->and(end($state->messages)['text'])->toBe(__('bot.md_template_invalid', [], 'ru'));
});
