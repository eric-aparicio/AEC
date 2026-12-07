<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Language: the user's choice, else the organization's, else the browser's.
 */
class SetLocale
{
    const SUPPORTED = ['en' => 'English', 'es' => 'Español'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $locale = $user?->locale
            ?: $user?->tenant?->locale
            ?: $request->session()->get('locale')
            ?: $request->getPreferredLanguage(array_keys(self::SUPPORTED));

        if (! array_key_exists((string) $locale, self::SUPPORTED)) {
            $locale = config('app.fallback_locale', 'en');
        }

        app()->setLocale($locale);

        return $next($request);
    }
}
