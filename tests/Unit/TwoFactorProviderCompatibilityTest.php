<?php

use App\Services\TwoFactorAuthenticationProvider;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PragmaRX\Google2FA\Google2FA;

uses(Tests\TestCase::class);

function fixedTwoFactorCompatibilityEngine(): Google2FA
{
    return new class extends Google2FA
    {
        public function getTimestamp()
        {
            return intdiv(1793836800, 30);
        }
    };
}

test('authenticator scoped replay protection respects configurable OTP windows including zero', function (int $window, int $offset, bool $allowed) {
    config(['fortify-options.two-factor-authentication.window' => $window]);
    $engine = fixedTwoFactorCompatibilityEngine();
    $cache = new Repository(new ArrayStore);
    $provider = new TwoFactorAuthenticationProvider($engine, $cache);
    $secret = 'JBSWY3DPEHPK3PXP';
    $code = $engine->oathTotp($secret, $engine->getTimestamp() + $offset);

    expect($provider->verify($secret, $code))->toBe($allowed);
    if ($allowed) {
        expect($provider->verify($secret, $code))->toBeFalse();
        foreach (array_keys($cache->getStore()->all()) as $key) {
            expect($key)->not->toContain($secret)->not->toContain($code);
        }
    } else {
        expect($cache->getStore()->all())->toBe([]);
    }
})->with([
    'zero window current code' => [0, 0, true],
    'zero window previous code' => [0, -1, false],
    'custom window previous code' => [2, -2, true],
    'default window future code' => [1, 1, true],
    'custom window future code' => [2, 2, true],
    'outside custom window' => [2, -3, false],
]);

test('existing legacy replay markers remain denied until expiry without creating new global markers', function () {
    $engine = fixedTwoFactorCompatibilityEngine();
    $cache = new Repository(new ArrayStore);
    $provider = new TwoFactorAuthenticationProvider($engine, $cache);
    $first = 'JBSWY3DPAAAAAA2C';
    $second = 'JBSWY3DPAAAAAB76';
    $code = $engine->getCurrentOtp($first);
    expect($engine->getCurrentOtp($second))->toBe($code);
    $legacyKey = 'fortify.2fa_codes.'.md5($code);
    $cache->put($legacyKey, $engine->getTimestamp(), 60);

    expect($provider->verify($first, $code))->toBeFalse()
        ->and($provider->verify($second, $code))->toBeFalse();
    $this->travel(61)->seconds();
    expect($cache->has($legacyKey))->toBeFalse()
        ->and($provider->verify($first, $code))->toBeTrue()
        ->and($provider->verify($second, $code))->toBeTrue()
        ->and($provider->verify($first, $code))->toBeFalse()
        ->and($cache->has($legacyKey))->toBeFalse();
});
