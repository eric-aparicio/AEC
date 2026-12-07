<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Second step of the password sign-in for users with two-factor enabled.
 */
class TwoFactorChallengeController extends Controller
{
    public function create(Request $request)
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function store(Request $request)
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => __('Your sign-in expired. Please try again.')]);
        }

        $request->validate([
            'code'          => 'nullable|string|max:10',
            'recovery_code' => 'nullable|string|max:32',
        ]);

        $key = 'two-factor:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'code' => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        if (! $this->passes($user, $request)) {
            RateLimiter::hit($key);
            throw ValidationException::withMessages([
                'code' => __('The code is not valid.'),
            ]);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull('login.remember', false);
        $request->session()->forget(['login.id', 'login.expires']);

        Auth::login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    protected function passes(User $user, Request $request): bool
    {
        if ($code = $request->input('code')) {
            $step = Totp::verify($user->two_factor_secret, $code);
            // Each code can be used once
            if ($step === null || Cache::get("2fa-step:{$user->id}") >= $step) {
                return false;
            }
            Cache::put("2fa-step:{$user->id}", $step, now()->addMinutes(5));

            return true;
        }

        if ($recovery = strtolower(trim((string) $request->input('recovery_code')))) {
            $codes = $user->two_factor_recovery_codes ?? [];
            $match = collect($codes)->first(fn ($c) => hash_equals($c, $recovery));
            if (! $match) {
                return false;
            }
            $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$match]))])->save();

            AuditLog::record(
                tenantId:   $user->tenant_id,
                entityType: 'user',
                entityId:   $user->id,
                action:     'recovery_code_used',
                actorId:    $user->id,
                newValue:   ['remaining' => count($codes) - 1],
            );

            return true;
        }

        return false;
    }

    protected function pendingUser(Request $request): ?User
    {
        $id = $request->session()->get('login.id');
        if (! $id || $request->session()->get('login.expires', 0) < now()->timestamp) {
            return null;
        }

        $user = User::withoutGlobalScopes()->where('is_active', true)->find($id);

        return $user?->hasTwoFactor() ? $user : null;
    }
}
