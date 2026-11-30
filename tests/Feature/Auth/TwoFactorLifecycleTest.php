<?php

use App\Models\User;
use App\Services\AccountActivation;
use App\Services\UserAdministration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    fakeBot();
    // Real HMAC verification with a deterministic 30-second counter. No mocked
    // Fortify provider or verification outcome; avoid host clock boundary drift.
    $this->mfaEngine = new class extends Google2FA
    {
        public function getTimestamp()
        {
            return intdiv(1793836800, 30); // 2026-11-05 00:00:00 UTC.
        }
    };
    app()->instance(Google2FA::class, $this->mfaEngine);
    app()->forgetInstance(TwoFactorAuthenticationProvider::class);
    $this->secret = 'JBSWY3DPEHPK3PXP';
    $this->otp = $this->mfaEngine->getCurrentOtp($this->secret);
    $this->mfaUser = User::factory()->create([
        'password' => 'Scenario-Password-2026', 'password_change_required' => false,
        'password_change_due_at' => null, 'is_active' => true, 'account_status' => 'approved',
    ]);
    $this->mfaUser->forceFill([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['fixture-recovery-1', 'fixture-recovery-2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    Cache::flush();
});

function twoFactorLifecycleBegin(bool $remember = false): void
{
    test()->post(route('login.store'), ['phone' => test()->mfaUser->phone,
        'password' => 'Scenario-Password-2026', 'remember' => $remember])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', test()->mfaUser->id);
    test()->assertGuest();
}

test('two factor valid real OTP completes first factor challenge rotates session and grants business access', function () {
    twoFactorLifecycleBegin();
    $before = app('session')->getId();
    $codes = $this->mfaUser->two_factor_recovery_codes;
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent()
        ->assertSessionMissing('login.id')->assertSessionMissing('login.remember');
    $this->assertAuthenticatedAs($this->mfaUser);
    expect(app('session')->getId())->not->toBe($before)
        ->and($this->mfaUser->fresh()->two_factor_recovery_codes)->toBe($codes);
    $this->getJson(route('dashboard'))->assertOk();
});

test('two factor malformed or invalid codes keep user guest and preserve recovery material', function (array $input, string $field) {
    twoFactorLifecycleBegin();
    $codes = $this->mfaUser->two_factor_recovery_codes;
    $this->postJson(route('two-factor.login.store'), $input)->assertUnprocessable()->assertJsonValidationErrors($field)
        ->assertSessionHas('login.id', $this->mfaUser->id);
    $this->assertGuest();
    expect($this->mfaUser->fresh()->two_factor_recovery_codes)->toBe($codes);
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent();
    $this->assertAuthenticatedAs($this->mfaUser);
})->with([
    'invalid OTP' => [['code' => 'not-a-valid-otp'], 'code'],
    'empty challenge' => [[], 'code'],
    'malformed OTP' => [['code' => ['123456']], 'code'],
    'invalid recovery' => [['recovery_code' => 'unrecognised-recovery'], 'recovery_code'],
    'malformed recovery' => [['recovery_code' => ['fixture-recovery-1']], 'recovery_code'],
]);

test('two factor recovery code logs in once and cannot be reused in a fresh password challenge', function () {
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'fixture-recovery-1'])->assertNoContent()
        ->assertSessionMissing('login.id');
    $this->assertAuthenticatedAs($this->mfaUser);
    $remaining = $this->mfaUser->fresh()->recoveryCodes();
    expect($remaining)->toHaveCount(2)->not->toContain('fixture-recovery-1')->toContain('fixture-recovery-2');
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'fixture-recovery-1'])
        ->assertUnprocessable()->assertJsonValidationErrors('recovery_code');
    $this->assertGuest();
    expect($this->mfaUser->fresh()->recoveryCodes())->toBe($remaining);
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'fixture-recovery-2'])->assertNoContent();
    $this->assertAuthenticatedAs($this->mfaUser);
});

test('two factor OTP replay is rejected within the same counter in a new password challenge', function () {
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent();
    $this->post(route('logout'))->assertRedirect();
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->assertGuest();
    expect($this->mfaUser->fresh()->recoveryCodes())->toContain('fixture-recovery-1');
});

test('two factor valid OTP cannot log in without an outstanding first factor challenge', function () {
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->assertGuest();
    $this->get(route('two-factor.login'))->assertRedirect(route('login'));
    expect($this->mfaUser->fresh()->recoveryCodes())->toContain('fixture-recovery-1', 'fixture-recovery-2');
});

test('two factor second completion request after login does not consume another recovery code', function () {
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'fixture-recovery-1'])->assertNoContent();
    $codes = $this->mfaUser->fresh()->two_factor_recovery_codes;
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'fixture-recovery-2'])->assertRedirect();
    $this->assertAuthenticatedAs($this->mfaUser);
    expect($this->mfaUser->fresh()->two_factor_recovery_codes)->toBe($codes);
});

test('two factor deactivation after password challenge denies OTP and clears pending identity', function () {
    $admin = makeUserWithRole('superadmin');
    twoFactorLifecycleBegin();
    $codes = $this->mfaUser->two_factor_recovery_codes;
    app(AccountActivation::class)->update($admin, $this->mfaUser->id, false);
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertForbidden()
        ->assertSessionMissing('login.id')->assertSessionMissing('login.remember');
    $this->assertGuest();
    expect($this->mfaUser->fresh()->two_factor_recovery_codes)->toBe($codes);
});

test('two factor account approval revoked during challenge cannot obtain business access after second factor', function (string $status) {
    $admin = makeUserWithRole('superadmin');
    twoFactorLifecycleBegin();
    app(UserAdministration::class)->update($admin, $this->mfaUser->id, ['account_status' => $status]);
    // Existing login contract permits identity authentication for active pending
    // accounts; EnsureApprovedAccount denies their subsequent business requests.
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent();
    $this->getJson(route('dashboard'))->assertForbidden();
    $this->getJson(route('requests'))->assertForbidden();
    expect($this->mfaUser->fresh()->account_status)->toBe($status);
})->with(['pending', 'rejected']);

test('two factor password change requirement raised during challenge remains enforced after OTP', function () {
    $admin = makeUserWithRole('superadmin');
    twoFactorLifecycleBegin();
    app(UserAdministration::class)->update($admin, $this->mfaUser->id, ['password_change_required' => true]);
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent();
    $this->getJson(route('dashboard'))->assertForbidden()->assertJsonPath('redirect', route('user-password.edit'));
    $this->get(route('user-password.edit'))->assertOk();
});

test('two factor remember choice survives challenge and only issues recaller after valid second factor', function () {
    twoFactorLifecycleBegin(true);
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertNoContent()
        ->assertCookie(Auth::guard('web')->getRecallerName())->assertSessionMissing('login.remember');
    $this->assertAuthenticatedAs($this->mfaUser);
});

test('two factor actual challenge submissions enforce the five attempt limit without authentication', function () {
    twoFactorLifecycleBegin();
    foreach (range(1, 5) as $attempt) {
        $this->postJson(route('two-factor.login.store'), ['code' => 'bad-code'])->assertUnprocessable();
    }
    $this->postJson(route('two-factor.login.store'), ['code' => $this->otp])->assertTooManyRequests();
    $this->assertGuest();
    expect($this->mfaUser->fresh()->recoveryCodes())->toContain('fixture-recovery-1', 'fixture-recovery-2');
});

test('two factor valid OTPs of two distinct accounts do not consume each others challenge', function (bool $collision) {
    // A deterministic birthday collision of real HMAC-SHA1/TOTP at the fixed
    // counter, not a provider mock or identical secret reused by two users.
    $firstSecret = 'JBSWY3DPAAAAAA2C';
    $secondSecret = $collision ? 'JBSWY3DPAAAAAB76' : 'KRSXG5DSNFXGOIDB';
    $firstCode = $this->mfaEngine->getCurrentOtp($firstSecret);
    $secondCode = $this->mfaEngine->getCurrentOtp($secondSecret);
    expect($firstSecret)->not->toBe($secondSecret);
    expect($firstCode === $secondCode)->toBe($collision);
    expect($this->mfaEngine->verifyKey($firstSecret, $firstCode))->toBeTrue()
        ->and($this->mfaEngine->verifyKey($secondSecret, $secondCode))->toBeTrue();
    $first = $this->mfaUser;
    $first->forceFill(['two_factor_secret' => encrypt($firstSecret)])->save();
    $second = User::factory()->create(['password' => 'Scenario-Password-2026',
        'password_change_required' => false, 'password_change_due_at' => null,
        'account_status' => 'approved', 'is_active' => true]);
    $second->forceFill(['two_factor_secret' => encrypt($secondSecret),
        'two_factor_recovery_codes' => encrypt(json_encode(['other-recovery-1', 'other-recovery-2'])),
        'two_factor_confirmed_at' => now()])->save();
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['code' => $firstCode])->assertNoContent();
    $this->assertAuthenticatedAs($first);
    $this->post(route('logout'))->assertRedirect();
    $this->mfaUser = $second;
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['code' => $secondCode])->assertNoContent();
    $this->assertAuthenticatedAs($second);
})->with(['different valid codes' => false, 'coincidentally equal valid codes' => true]);

function twoFactorLifecyclePasswordConfirm(): void
{
    test()->postJson(route('password.confirm.store'), ['password' => 'Scenario-Password-2026'])->assertCreated();
    test()->getJson(route('password.confirmation'))->assertOk()->assertJsonPath('confirmed', true);
}

function twoFactorLifecycleAuthenticated(): void
{
    twoFactorLifecycleBegin();
    test()->postJson(route('two-factor.login.store'), ['code' => test()->otp])->assertNoContent();
    test()->assertAuthenticatedAs(test()->mfaUser);
}

test('two factor enrollment real authenticated lifecycle confirms password setup OTP rotates recovery and disables', function () {
    $this->mfaUser->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $this->post(route('login.store'), ['phone' => $this->mfaUser->phone, 'password' => 'Scenario-Password-2026'])->assertRedirect();
    $this->assertAuthenticatedAs($this->mfaUser);
    $this->getJson(route('password.confirmation'))->assertOk()->assertJsonPath('confirmed', false);
    $this->postJson(route('two-factor.enable'))->assertStatus(423);
    expect($this->mfaUser->fresh()->two_factor_secret)->toBeNull();
    $this->postJson(route('password.confirm.store'), ['password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->getJson(route('password.confirmation'))->assertOk()->assertJsonPath('confirmed', false);
    twoFactorLifecyclePasswordConfirm();
    $this->get(route('two-factor.show'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('settings/TwoFactor')->where('twoFactorEnabled', false)->where('requiresConfirmation', true));
    $this->postJson(route('two-factor.enable'))->assertOk();
    $fresh = $this->mfaUser->fresh();
    expect($fresh->two_factor_secret)->not->toBeNull()->and($fresh->two_factor_confirmed_at)->toBeNull()
        ->and($fresh->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    expect($secret)->toBe(decrypt($fresh->two_factor_secret));
    $qr = $this->getJson(route('two-factor.qr-code'))->assertOk()->json();
    expect($qr['svg'])->toContain('<svg')->and($qr['url'])->toContain('otpauth://totp/', 'secret='.$secret);
    $codes = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
    expect($codes)->toHaveCount(8)->and(count(array_unique($codes)))->toBe(8)
        ->and($fresh->recoveryCodes())->toBe($codes);
    $this->postJson(route('two-factor.confirm'), ['code' => 'not-an-otp'])->assertUnprocessable()->assertJsonValidationErrors('code');
    expect($this->mfaUser->fresh()->two_factor_confirmed_at)->toBeNull();
    $code = $this->mfaEngine->getCurrentOtp($secret);
    $this->postJson(route('two-factor.confirm'), ['code' => $code])->assertOk();
    expect($this->mfaUser->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
    $this->get(route('two-factor.show'))->assertOk()->assertInertia(fn ($page) => $page->where('twoFactorEnabled', true));
    $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertOk();
    $new = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
    expect($new)->toHaveCount(8)->and(array_intersect($codes, $new))->toBe([])
        ->and($this->mfaUser->fresh()->recoveryCodes())->toBe($new);
    $this->deleteJson(route('two-factor.disable'))->assertOk();
    $fresh = $this->mfaUser->fresh();
    expect($fresh->two_factor_secret)->toBeNull()->and($fresh->two_factor_recovery_codes)->toBeNull()
        ->and($fresh->two_factor_confirmed_at)->toBeNull()->and($fresh->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertExactJson([]);
    $this->getJson(route('two-factor.secret-key'))->assertNotFound();
    $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson([]);
    $this->get(route('two-factor.show'))->assertOk()->assertInertia(fn ($page) => $page->where('twoFactorEnabled', false));
    $this->post(route('logout'))->assertRedirect();
    $this->post(route('login.store'), ['phone' => $this->mfaUser->phone, 'password' => 'Scenario-Password-2026'])
        ->assertRedirect()->assertSessionMissing('login.id');
    $this->assertAuthenticatedAs($this->mfaUser);
});

$mfaEnrollmentEndpoints = [
    'enable' => ['POST', 'two-factor.enable'],
    'confirm' => ['POST', 'two-factor.confirm'],
    'disable' => ['DELETE', 'two-factor.disable'],
    'qr' => ['GET', 'two-factor.qr-code'],
    'secret' => ['GET', 'two-factor.secret-key'],
    'read recovery' => ['GET', 'two-factor.recovery-codes'],
    'rotate recovery' => ['POST', 'two-factor.regenerate-recovery-codes'],
    'settings' => ['GET', 'two-factor.show'],
];

test('two factor enrollment protected endpoints require fresh password confirmation without mutating secrets', function (string $method, string $name) {
    twoFactorLifecycleAuthenticated();
    $before = $this->mfaUser->fresh()->getAttributes();
    $this->json($method, route($name), ['code' => $this->otp])->assertStatus(423);
    expect($this->mfaUser->fresh()->getAttributes())->toBe($before);
})->with($mfaEnrollmentEndpoints);

test('two factor enrollment unauthenticated endpoints never expose or alter factor material', function (string $method, string $name) {
    $before = $this->mfaUser->fresh()->getAttributes();
    $this->json($method, route($name), ['code' => $this->otp])->assertUnauthorized();
    $this->assertGuest();
    expect($this->mfaUser->fresh()->getAttributes())->toBe($before);
})->with($mfaEnrollmentEndpoints + [
    'confirmation status' => ['GET', 'password.confirmation'],
    'password confirm' => ['POST', 'password.confirm.store'],
]);

test('two factor enrollment expired password confirmation becomes false and protects factor secrets again', function () {
    twoFactorLifecycleAuthenticated();
    twoFactorLifecyclePasswordConfirm();
    $this->withSession(['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1]);
    $this->getJson(route('password.confirmation'))->assertOk()->assertJsonPath('confirmed', false);
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertStatus(423);
});

test('two factor enrollment repeated default enable is idempotent for an already confirmed factor', function () {
    twoFactorLifecycleAuthenticated();
    twoFactorLifecyclePasswordConfirm();
    $before = $this->mfaUser->fresh()->getAttributes();
    $this->postJson(route('two-factor.enable'))->assertOk();
    expect($this->mfaUser->fresh()->getAttributes())->toBe($before);
});

test('two factor enrollment secrets and recovery reads stay scoped to the authenticated principal despite foreign query ids', function () {
    $first = $this->mfaUser;
    $firstMaterial = $first->fresh()->getAttributes();
    twoFactorLifecycleAuthenticated();
    twoFactorLifecyclePasswordConfirm();
    $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJsonPath('secretKey', $this->secret);
    $this->post(route('logout'))->assertRedirect();
    $firstMaterial = $first->fresh()->getAttributes();
    $otherSecret = 'KRSXG5DSNFXGOIDB';
    $otherCode = $this->mfaEngine->getCurrentOtp($otherSecret);
    expect($otherCode)->not->toBe($this->otp);
    $second = User::factory()->create(['password' => 'Scenario-Password-2026', 'password_change_required' => false,
        'password_change_due_at' => null, 'account_status' => 'approved', 'is_active' => true]);
    $second->forceFill(['two_factor_secret' => encrypt($otherSecret), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['second-owner-recovery']))])->save();
    $this->mfaUser = $second;
    twoFactorLifecycleBegin();
    $this->postJson(route('two-factor.login.store'), ['code' => $otherCode])->assertNoContent();
    twoFactorLifecyclePasswordConfirm();
    $this->getJson(route('two-factor.secret-key', ['user_id' => $first->id]))->assertOk()->assertJsonPath('secretKey', $otherSecret);
    $this->getJson(route('two-factor.recovery-codes', ['user_id' => $first->id]))->assertOk()->assertExactJson(['second-owner-recovery']);
    expect($first->fresh()->getAttributes())->toBe($firstMaterial);
});

test('two factor enrollment explicit force mode rotates owned factor material while default enable does not', function () {
    twoFactorLifecycleAuthenticated();
    twoFactorLifecyclePasswordConfirm();
    $before = $this->mfaUser->fresh();
    $this->postJson(route('two-factor.enable'), ['force' => true])->assertOk();
    $fresh = $this->mfaUser->fresh();
    expect(decrypt($fresh->two_factor_secret))->not->toBe(decrypt($before->two_factor_secret))
        ->and($fresh->recoveryCodes())->toHaveCount(8)
        ->and(array_intersect($fresh->recoveryCodes(), $before->recoveryCodes()))->toBe([]);
    $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJsonPath('secretKey', decrypt($fresh->two_factor_secret));
});

test('two factor enrollment confirmation rejects malformed OTP shape without server error or confirmation write', function (mixed $code) {
    $this->mfaUser->forceFill(['two_factor_confirmed_at' => null])->save();
    // An authenticated password-confirmed setup session; no completed second
    // factor existed at the beginning of this fixture's enrollment phase.
    $this->actingAs($this->mfaUser)->withSession(['auth.password_confirmed_at' => time()]);
    $before = $this->mfaUser->fresh()->only(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
    $response = $this->postJson(route('two-factor.confirm'), ['code' => $code]);
    expect($this->mfaUser->fresh()->only(array_keys($before)))->toBe($before);
    $response->assertUnprocessable()->assertJsonValidationErrors('code');
})->with([
    'array' => [['123456']],
    'object' => [['unexpected' => '123456']],
    'integer' => [123456],
    'boolean' => [true],
    'null' => [null],
    'empty string' => [''],
    'empty array' => [[]],
]);
