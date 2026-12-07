<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user()?->only('id', 'name', 'email', 'role', 'tenant_id', 'locale', 'email_verified_at'),
                'canCreateExceptions' => (bool) $request->user()?->can('create', \App\Models\ExceptionRequest::class),
            ],
            'locale'       => app()->getLocale(),
            'locales'      => \App\Http\Middleware\SetLocale::SUPPORTED,
            'translations' => fn () => self::translations(app()->getLocale()),
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error'   => $request->session()->get('error'),
            ],
            'approvalsCount' => fn () => $request->user()
                ? app(\App\Services\ApprovalEngine::class)->actionableStepsQuery($request->user())->count()
                : 0,
        ];
    }

    /** UI dictionary for the front-end (English keys → translated text) */
    public static function translations(string $locale): array
    {
        if ($locale === 'en') {
            return [];
        }

        return once(function () use ($locale) {
            $path = lang_path("{$locale}.json");

            return is_file($path) ? json_decode(file_get_contents($path), true) : [];
        });
    }
}
