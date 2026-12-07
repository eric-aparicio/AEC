<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session of users who were deactivated, or whose organization
 * was suspended, after they signed in.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A null value means the attribute was never loaded (DB default: active)
        if ($user && ($user->is_active === false || $user->tenant?->is_active === false)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'email' => __('Your account or organization has been deactivated.'),
            ]);
        }

        return $next($request);
    }
}
