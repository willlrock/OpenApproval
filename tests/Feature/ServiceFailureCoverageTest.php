<?php

use App\Models\ApprovalRequest;
use App\Services\DeadlineNotifier;
use App\Services\PdfImport\ParsedPaymentRequest;
use App\Services\PdfImport\PaymentRequestPdfMatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
});

it('isolates Telegram and logger failures while notifying deadlines', function (bool $loggerFails) {
    $user = makeUserWithRole('approver');
    $this->mock(Nutgram::class)->shouldReceive('sendMessage')->andThrow(new RuntimeException('Unavailable'));
    if ($loggerFails) {
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Read-only logs'));
    } else {
        Log::shouldReceive('warning')->once()->with('DeadlineNotifier send failed', Mockery::on(fn ($context) => $context['user_id'] === $user->id));
    }
    expect(app(DeadlineNotifier::class)->send($user, 'bot.dl_payment_today', ['id' => 1]))->toBeFalse();
})->with([false, true]);

it('does not infer a PDF project from absent identifiers or a different company', function (array $parties) {
    $project = makeProject('Alpha Factory');
    $project->update(['company_name' => 'Alpha LLC', 'inn' => '123456789', 'aliases' => 'Alpha']);
    $parsed = new ParsedPaymentRequest(null, null, null, null, null, null, null, $parties, [], [], []);
    $result = app(PaymentRequestPdfMatcher::class)->matchProjectAndSupplier($parsed, collect([$project]));
    expect($result)->toBe(['project' => null, 'project_party' => null, 'supplier_party' => null, 'confidence' => 'none']);
})->with([[[['name' => null, 'inn' => null]]], [[['name' => 'Other Industrial Group', 'inn' => '---']]], [[]]]);

it('matches a PDF party without inventing a supplier when no second party exists', function () {
    $project = makeProject('Alpha Factory');
    $project->update(['inn' => '123456789']);
    $parsed = new ParsedPaymentRequest(null, null, null, null, null, null, null, [['inn' => '123456789'], []], [], [], []);
    $result = app(PaymentRequestPdfMatcher::class)->matchProjectAndSupplier($parsed, collect([$project]));
    expect($result['project']->id)->toBe($project->id)->and($result['supplier_party'])->toBeNull();
});

it('rejects business dashboard access without an authenticated user', function () {
    expect(fn () => app(\App\Http\Middleware\CheckApprovalDashboardAccess::class)->handle(\Illuminate\Http\Request::create('/requests'), fn () => response('private')))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('checks approval policy against the pending participant and current level', function () {
    $owner = makeUserWithRole('requester');
    $signer = makeUserWithRole('approver');
    $project = makeProject();
    $signer->projects()->attach($project);
    $request = ApprovalRequest::create(['name' => 'Policy', 'type' => 'approval', 'status' => 'pending_approval', 'applicant_id' => $owner->id, 'project_id' => $project->id, 'expected_approval_level' => 1]);
    $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    $policy = app(\App\Policies\ApprovalRequestPolicy::class);
    expect($policy->approve($signer, $request))->toBeTrue()->and($policy->approve($owner, $request))->toBeFalse();
});

it('requires configured Telegram deployment credentials', function () {
    config(['nutgram.token' => '']);
    expect(fn () => app(\App\Services\TelegramDeploymentNotifier::class)->send(['deploy_chat_id' => '123'], 'Release'))->toThrow(RuntimeException::class, 'not configured');
});

it('returns safe access outcomes for absent pending and rejected Telegram accounts', function (string $status) {
    require_once app_path('Helpers/telegram.php');
    $user = makeUserWithRole('requester', ['account_status' => $status === 'absent' ? 'approved' : $status]);
    [$bot,$state] = flowBot($user);
    if ($status === 'absent') {
        $user->update(['telegram_id' => null]);
    }
    expect(checkUserAccess($bot))->toBeNull();
    finalizeApproval($bot, 999, null);
    if ($status !== 'absent') {
        expect($state->messages)->not->toBeEmpty();
    }
})->with(['absent', 'pending', 'rejected']);

it('keeps management approval helper errors retryable', function () {
    require_once app_path('Helpers/telegram.php');
    $user = makeUserWithRole('approver');
    [$bot,$state] = flowBot($user);
    finalizeManagementDocumentApproval($bot, 999, $user, null);
    expect(json_encode($state->messages, JSON_UNESCAPED_UNICODE))->toContain('доступ отозван');
});

it('extracts bilingual contract parties and a standalone document date', function () {
    $parser = app(\App\Services\PdfImport\PaymentRequestPdfParser::class);
    $parsed = $parser->parseText('Договор № A1'."\n".'Дата 20.10.2026'."\n".'"Supplier LLC" (именуемый Исполнитель) и "Customer LLC" (именуемый Заказчик)'."\n".'ИНН: 123456789 ИНН: 123456789 ИНН: 987654321');
    expect($parsed->documentDate)->toBe('20.10.2026')->and($parsed->inns)->toBe(['123456789', '987654321'])->and($parsed->parties)->toHaveCount(2)->and($parsed->parties[0]['name'])->toContain('Supplier LLC')->and($parsed->parties[1]['name'])->toContain('Customer LLC');
});

it('synchronous deadline sweeps complete against an empty application', function () {
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $this->artisan('deadlines:check', ['--sync' => true])->expectsOutputToContain('Done (sync).')->assertSuccessful();
});

it('invalid phone recovery requests neither disclose accounts nor create tokens', function () {
    $this->post(route('password.email'), ['phone' => '123'])->assertRedirect()->assertSessionHas('status');
    expect(\Illuminate\Support\Facades\DB::table('web_password_recoveries')->count())->toBe(0);
});

it('rolls back the recovery token when Telegram delivery fails', function () {
    $user = makeUserWithRole('requester', ['phone' => '+998900009811']);
    $this->mock(Nutgram::class)->shouldReceive('sendMessage')->andThrow(new RuntimeException('Transport unavailable'));
    $this->post(route('password.email'), ['phone' => $user->phone])->assertRedirect()->assertSessionHas('status');
    expect(\Illuminate\Support\Facades\DB::table('web_password_recoveries')->count())->toBe(0);
});

it('does not replace an already registered Telegram identity during linking', function () {
    $target = makeUserWithRole('requester', ['telegram_id' => null]);
    $existing = makeUserWithRole('requester');
    $link = app(\App\Services\TelegramAccountLink::class);
    $token = $link->issue($target);
    expect(fn () => $link->consume($token, $existing->telegram_id, 'newname'))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($existing->fresh()->telegram_id)->not->toBeNull()->and($target->fresh()->telegram_id)->toBeNull();
});

it('does not delete a request containing an already paid tranche', function () {
    $owner = makeUserWithRole('requester');
    $request = ApprovalRequest::create(['name' => 'Paid history', 'type' => 'approval', 'status' => 'rejected', 'applicant_id' => $owner->id, 'project_id' => makeProject()->id]);
    $request->tranches()->create(['amount' => 10, 'status' => 'paid']);
    expect(fn () => app(\App\Services\RequestDeletion::class)->delete($request->id, $owner))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($request->fresh()->deleted_at)->toBeNull();
});

it('does not publish a protocol path if private storage rejects the PDF', function () {
    $request = ApprovalRequest::create(['name' => 'Storage failure', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id]);
    $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
    $pdf->shouldReceive('output')->once()->andReturn('%PDF-fixture');
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()->andReturn($pdf);
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(fn () => app(\App\Services\PdfGeneratorService::class)->generateProtocol($request))->toThrow(RuntimeException::class, 'сохранить протокол');
    expect($request->fresh()->pdf_url)->toBeNull();
});

it('writes only the protected protocol link into the optional Google Sheets integration', function () {
    config(['google_sheets.spreadsheet_id' => 'fixture-sheet', 'google_sheets.sheet_name' => 'Requests']);
    $request = ApprovalRequest::create(['name' => 'Sheets', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id, 'pdf_url' => 'protocols/private.pdf']);
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('spreadsheet')->once()->with('fixture-sheet')->andReturnSelf();
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('sheet')->once()->with('Requests')->andReturnSelf();
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('range')->with("'Requests'!A:A")->once()->andReturnSelf();
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('range')->with("'Requests'!A:H")->once()->andReturnSelf();
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('valueRenderOption')->with('UNFORMATTED_VALUE')->once()->andReturnSelf();
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('all')->once()->andReturn([]);
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('append')->once()->with(Mockery::on(fn ($rows) => $rows[0][7] === route('requests.protocol', $request->id)));
    \App\Services\GoogleSheetsService::append($request);
});

it('rejects an approval from an eligible project member outside the assigned route', function () {
    $owner = makeUserWithRole('requester');
    $actor = makeUserWithRole('approver');
    $project = makeProject();
    $actor->projects()->attach($project);
    $request = ApprovalRequest::create(['name' => 'Route guard', 'type' => 'approval', 'status' => 'pending_approval', 'applicant_id' => $owner->id, 'project_id' => $project->id, 'expected_approval_level' => 1]);
    expect(fn () => app(\App\Services\ApprovalWorkflow::class)->approve($request->id, $actor, null))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($request->fresh()->status)->toBe('pending_approval');
});

it('captures the applicant signature before committing an ordinary approval', function () {
    $owner = makeUserWithRole('requester', ['signature_path' => 'signatures/owner.png']);
    $actor = makeUserWithRole('approver');
    $project = makeProject();
    $actor->projects()->attach($project);
    $request = ApprovalRequest::create(['name' => 'Capture before decision', 'type' => 'approval', 'status' => 'pending_approval', 'applicant_id' => $owner->id, 'project_id' => $project->id, 'expected_approval_level' => 1]);
    $request->approvals()->create(['approver_id' => $actor->id, 'level' => 1, 'status' => 'pending']);
    $this->mock(\App\Services\ManagementDocumentService::class)->shouldReceive('captureApplicantSignature')->once()->with(Mockery::on(fn ($model) => $model->id === $request->id));
    app(\App\Services\ApprovalWorkflow::class)->approve($request->id, $actor, null);
    expect($request->fresh()->status)->toBe('approved');
});

it('rejects malformed Telegram link tokens without looking up unrelated accounts', function () {
    expect(fn () => app(\App\Services\TelegramAccountLink::class)->consume('short', 123, null))->toThrow(\Illuminate\Validation\ValidationException::class);
});
it('extracts a numbered invoice date and named party columns', function () {
    $parsed = app(\App\Services\PdfImport\PaymentRequestPdfParser::class)->parseText("Счет № AA1 от 20.10.2026\nНаименование: Vendor LLC ИНН: 123456789\nНаименование: Customer LLC ИНН: 987654321");
    expect($parsed->documentDate)->toBe('20.10.2026')->and(array_column($parsed->parties, 'name'))->toBe(['Vendor LLC', 'Customer LLC']);
});
it('keeps an empty search unfiltered and describes converted suppliers safely', function () {
    $request = ApprovalRequest::create(['name' => 'Converted', 'type' => 'approval', 'status' => 'approved', 'supplier_name' => 'Vendor <safe>', 'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => makeProject()->id]);
    expect(ApprovalRequest::search('   ')->count())->toBe(1)->and(app(\App\Services\RequestEventMessage::class)->text($request, 'converted', [], 'ru'))->toContain('Vendor <safe>');
});
it('does not deliver resubmission messages to an applicant without Telegram', function () {
    $owner = makeUserWithRole('requester', ['telegram_id' => null]);
    $request = ApprovalRequest::create(['name' => 'Resubmitted', 'type' => 'approval', 'status' => 'pending_approval', 'applicant_id' => $owner->id, 'project_id' => makeProject()->id]);
    $effects = app(\App\Services\RequestEffects::class);
    $effects->record($request, 'route-resubmitted');
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $id = \Illuminate\Support\Facades\DB::table('request_effects')->value('id');
    $effects->deliver($id);
    expect(\Illuminate\Support\Facades\DB::table('request_effects')->where('id', $id)->value('completed_at'))->not->toBeNull();
});
it('revoked accounts cannot use a previously issued password reset token', function () {
    $user = makeUserWithRole('requester', ['account_status' => 'rejected']);
    $token = str_repeat('t', 64);
    \Illuminate\Support\Facades\DB::table('web_password_recoveries')->insert(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(30)]);
    $this->post(route('password.update'),['token' => $token, 'password' => 'Strongpassword123', 'password_confirmation' => 'Strongpassword123'])->assertSessionHasErrors('token');
    expect(\Illuminate\Support\Facades\DB::table('web_password_recoveries')->count())->toBe(1);
});
