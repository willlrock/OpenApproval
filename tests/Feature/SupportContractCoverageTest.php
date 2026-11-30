<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
require_once __DIR__.'/../../app/Helpers/telegram.php';
beforeEach(function () {
    seedRoles();
});
test('decoded payment DTO exposes all parsed fields through its public serialization contract', function () {
    $parsed = app(\App\Services\PdfImport\PaymentRequestPdfParser::class)->parseText("Договор №123\n01.10.2026\nИНН: 123456789\nИтого 10.00 USD");
    $data = $parsed->toArray();
    expect($data)->toHaveKeys(['document_type', 'document_number', 'document_date', 'total_amount', 'suggested_payment_amount', 'currency', 'prepayment_percent', 'parties', 'inns', 'bank_accounts', 'mfos'])->and($data['inns'])->toBe(['123456789']);
    $extractor = Mockery::mock(\App\Services\PdfImport\PdfTextExtractor::class);
    $extractor->shouldReceive('extract')->once()->with('input.pdf')->andReturn("ИНН: 123456789\nИтого 10.00 USD");
    $matcher = Mockery::mock(\App\Services\PdfImport\PaymentRequestPdfMatcher::class);
    $matcher->shouldReceive('matchProjectAndSupplier')->once()->andReturn(['project' => null, 'supplier_party' => null]);
    $service = new \App\Services\PdfImport\PaymentRequestPdfImportService($extractor, app(\App\Services\PdfImport\PaymentRequestPdfParser::class), $matcher);
    expect($service->analyze('input.pdf', collect())['parsed']->inns)->toBe(['123456789']);
});
test('administrative middleware redirects guests denies employees and permits administrators', function (string $role) {
    $request = Request::create('/administrative');
    $request->setUserResolver(fn () => $role === 'guest' ? null : makeUserWithRole($role));
    $middleware = app(\App\Http\Middleware\AdminMiddleware::class);
    if ($role === 'requester') {
        expect(fn () => $middleware->handle($request, fn () => response('allowed')))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        return;
    }
    $response = $middleware->handle($request, fn () => response('allowed'));
    expect($response->getStatusCode())->toBe($role === 'guest' ? 302 : 200);
})->with(['guest', 'requester', 'admin', 'superadmin']);
test('profile delete request validates the authenticated password', function (bool $correct) {
    $user = User::factory()->role('requester')->create();
    $this->actingAs($user);
    Route::middleware('web')->delete('/test-profile-password', fn (\App\Http\Requests\Settings\ProfileDeleteRequest $request) => response('authorized'));
    $response = $this->delete('/test-profile-password', ['password' => $correct ? 'password' : 'incorrect']);
    if ($correct) {
        $response->assertOk();
    } else {
        $response->assertSessionHasErrors('password');
    }
})->with([true, false]);
test('Fortify creation ignores supplied privilege and approval attributes', function () {
    $user = app(\App\Actions\Fortify\CreateNewUser::class)->create(['full_name' => 'New Requester', 'phone' => '+998900008124', 'password' => 'Strongpassword123', 'password_confirmation' => 'Strongpassword123', 'role_id' => \App\Models\Role::where('name', 'superadmin')->value('id'), 'account_status' => 'approved']);
    expect($user->role)->toBe('requester')->and($user->account_status)->toBe('pending')->and($user->isApproved())->toBeFalse();
});

test('legacy password notice records a deadline and respects a concurrent password replacement', function (bool $changed) {
    $user = User::factory()->role('requester')->create(['password' => 'admin123']);
    $stale = User::find($user->id);
    if ($changed) {
        $user->update(['password' => 'NewSecurePassword123']);
    }
    $notice = app(\App\Services\PasswordChangeService::class)->notice($stale);
    if ($changed) {
        expect($notice)->toBeNull()->and($user->fresh()->password_change_required)->toBeFalse();

        return;
    }
    expect($notice)->toHaveKeys(['deadline', 'overdue'])->and($user->fresh()->password_change_required)->toBeTrue()->and($user->fresh()->password_change_due_at)->not->toBeNull();
})->with([true, false]);

test('legacy phone identities preserve exact login fallback and rethrow unrelated uniqueness failures', function () {
    $user = User::factory()->role('requester')->create(['phone' => 'legacy-identifier']);
    $service = app(\App\Services\PhoneIdentity::class);
    expect($service->matches('invalid'))->toBeEmpty()->and($service->forLogin('legacy-identifier')->id)->toBe($user->id);
    $previous = new PDOException('Unrelated unique constraint');
    $previous->errorInfo = ['23000', 19, 'UNIQUE constraint failed: projects.name'];
    $error = new \Illuminate\Database\UniqueConstraintViolationException('sqlite', 'insert into projects', [], $previous);
    expect(fn () => $service->persist(fn () => throw $error))->toThrow(\Illuminate\Database\UniqueConstraintViolationException::class);
});

test('bot translation helpers apply profile language and explicit overrides', function () {
    $user = makeUserWithRole('requester', ['lang' => 'en']);
    [$bot,$state] = flowBot($user);
    $english = \App\Helpers\BotLang::t($bot, 'bot.my_detail_header', ['id' => 17]);
    $russian = \App\Helpers\BotLang::tl('ru', 'bot.my_detail_header', ['id' => 17]);
    expect($english)->toContain('17')->and($russian)->toContain('17')->and($english)->not->toBe($russian);
});
