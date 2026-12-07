<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When the organization requires two-factor sign-in, users who have not set
 * it up can only reach their profile (to set it up) until they do.
 * Users signed in through SSO are exempt: the identity provider handles MFA.
 */
class EnsureTwoFactorEnrolled
{
    const ALLOWED = ['profile.*', 'two-factor.*', 'logout', 'verification.*', 'password.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user
            && ! $user->hasTwoFactor()
            && ! $request->session()->get('auth.via_sso')
            && ($user->tenant?->settings['require_two_factor'] ?? false)
            && ! $request->routeIs(...self::ALLOWED)
        ) {
            return redirect()->route('profile.edit')
                ->with('error', __('Your organization requires two-factor sign-in. Set it up to continue.'));
        }

        return $next($request);
    }
}
