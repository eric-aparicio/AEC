<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $user    = $request->user();
        $pending = $user->two_factor_secret && ! $user->two_factor_confirmed_at;

        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => session('status'),
            'twoFactor' => [
                'enabled'       => $user->hasTwoFactor(),
                'required'      => (bool) ($user->tenant?->settings['require_two_factor'] ?? false),
                'pending'       => (bool) $pending,
                'secret'        => $pending ? $user->two_factor_secret : null,
                'uri'           => $pending ? \App\Support\Totp::uri($user->two_factor_secret, $user->email, config('app.name')) : null,
                'recoveryCodes' => session('recoveryCodes'),
                'remaining'     => $user->hasTwoFactor() ? count($user->two_factor_recovery_codes ?? []) : null,
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
