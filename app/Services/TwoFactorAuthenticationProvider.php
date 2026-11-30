<?php

namespace App\Services;

use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;

class TwoFactorAuthenticationProvider extends FortifyTwoFactorAuthenticationProvider
{
    public function verify(#[\SensitiveParameter] $secret, #[\SensitiveParameter] $code): bool
    {
        // Setup confirmation does not use Fortify's validated login request.
        if (! is_string($code)) {
            return false;
        }

        // Honor already consumed codes during an upgrade. Never write legacy
        // global markers; their existing TTL drains the old collision behavior.
        if ($this->cache?->has('fortify.2fa_codes.'.md5($code))) {
            return false;
        }

        if (is_int($customWindow = config('fortify-options.two-factor-authentication.window'))) {
            $this->engine->setWindow($customWindow);
        }

        // Different authenticators can legitimately produce the same short OTP.
        // Keep secrets and codes out of cache keys while retaining replay checks.
        $key = 'fortify.2fa_codes.authenticator.'.hash_hmac('sha256', $code, $secret);
        // A non-null baseline returns the actual matched counter, including
        // codes from a device ahead of the server within the accepted window.
        $timestamp = $this->engine->verifyKeyNewer($secret, $code, $this->cache?->get($key) ?? 0);

        if ($timestamp === false) {
            return false;
        }

        $this->cache?->put($key, $timestamp, ($this->engine->getWindow() ?: 1) * 60);

        return true;
    }
}
