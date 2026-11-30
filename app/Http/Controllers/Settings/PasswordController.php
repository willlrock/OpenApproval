<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(): Response
    {
        return Inertia::render('settings/Password', [
            'passwordChangeRequired' => app(\App\Services\PasswordChangeService::class)->mustChange(auth()->user()),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            $user = \App\Models\User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->isApproved(), 403);
            if (! \Illuminate\Support\Facades\Hash::check($request->input('current_password'), $user->password)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['current_password' => 'Текущий пароль изменился. Введите действующий пароль.']);
            }
            // The current session stays signed in; every other one is revoked.
            app(\App\Services\PasswordChangeService::class)->replace($user, $request->password, keepSessionId: $request->session()->getId());
            auth()->setUser($user);
        });

        return back();
    }
}
