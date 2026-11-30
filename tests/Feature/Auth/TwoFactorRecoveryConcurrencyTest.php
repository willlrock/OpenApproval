<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\RecoveryCodeReplaced;

beforeEach(function () {
    $this->recoveryUser = User::factory()->create(['is_active' => true, 'account_status' => 'approved']);
    $this->recoveryUser->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode(['first-recovery', 'second-recovery'])),
    ])->save();
    Event::fake([RecoveryCodeReplaced::class]);
});

test('stale recovery users cannot reuse a consumed code and refusal renders as validation', function () {
    $stale = $this->recoveryUser->fresh();
    $this->recoveryUser->replaceRecoveryCode('first-recovery');
    $before = $this->recoveryUser->fresh()->getAttributes();
    try {
        $stale->replaceRecoveryCode('first-recovery');
        $this->fail('A consumed recovery code must be refused.');
    } catch (ValidationException $error) {
        $request = \Illuminate\Http\Request::create('/two-factor-challenge', 'POST');
        $request->headers->set('Accept', 'application/json');
        $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $error);
        expect($response->getStatusCode())->toBe(422)
            ->and(json_decode($response->getContent(), true)['errors'])->toHaveKey('recovery_code');
    }
    expect($stale->fresh()->getAttributes())->toBe($before);
    Event::assertDispatchedTimes(RecoveryCodeReplaced::class, 1);
});

test('distinct recovery codes consumed from stale users preserve both replacements', function () {
    $stale = $this->recoveryUser->fresh();
    $this->recoveryUser->replaceRecoveryCode('first-recovery');
    $firstReplacement = $this->recoveryUser->fresh()->recoveryCodes()[0];
    $stale->replaceRecoveryCode('second-recovery');
    expect($stale->fresh()->recoveryCodes())->toHaveCount(2)
        ->toContain($firstReplacement)->not->toContain('first-recovery', 'second-recovery');
    Event::assertDispatchedTimes(RecoveryCodeReplaced::class, 2);
});

test('stale recovery login cannot overwrite changed account or MFA state', function (string $change) {
    $stale = $this->recoveryUser->fresh();
    $attributes = match ($change) {
        'inactive' => ['is_active' => false],
        'unapproved' => ['account_status' => 'pending'],
        'disabled' => ['two_factor_secret' => null],
        'unconfirmed' => ['two_factor_confirmed_at' => null],
        'missing-codes' => ['two_factor_recovery_codes' => null],
        'secret' => ['two_factor_secret' => encrypt('DIFFERENTSECRETAA')],
        'password' => ['password' => bcrypt('New-password-2026')],
        'rotation' => ['two_factor_recovery_codes' => encrypt(json_encode(['rotated-code']))],
        default => [],
    };
    if ($change === 'deleted') {
        DB::table('users')->where('id', $stale->id)->delete();
    } else {
        DB::table('users')->where('id', $stale->id)->update($attributes);
    }
    $before = DB::table('users')->where('id', $stale->id)->first();
    expect(fn () => $stale->replaceRecoveryCode('first-recovery'))->toThrow(ValidationException::class);
    expect(DB::table('users')->where('id', $stale->id)->first())->toEqual($before);
    Event::assertNotDispatched(RecoveryCodeReplaced::class);
})->with(['inactive', 'unapproved', 'disabled', 'unconfirmed', 'missing-codes', 'secret', 'password', 'rotation', 'deleted']);
