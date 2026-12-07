<?php

namespace App\Providers;

use App\Models\ExceptionRequest;
use App\Policies\ExceptionRequestPolicy;
use App\Services\ApprovalEngine;
use App\Services\ExceptionRequestService;
use App\Services\RiskScoringService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(RiskScoringService::class);
        $this->app->singleton(ApprovalEngine::class);
        $this->app->singleton(ExceptionRequestService::class);
    }

    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        \Illuminate\Support\Facades\Schema::defaultStringLength(191);

        // Register policies
        Gate::policy(ExceptionRequest::class, ExceptionRequestPolicy::class);

        // Tenant administration screens (users, assets, vendors, rules)
        Gate::define('administer', fn (\App\Models\User $user) => $user->isTenantAdmin());
        Gate::define('platform', fn (\App\Models\User $user) => $user->isPlatformAdmin());

        // Mark queued e-mails as delivered
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Notifications\Events\NotificationSent::class, function ($event) {
            if ($event->notification instanceof \App\Notifications\ExceptionEvent && $event->notification->logId) {
                \App\Models\NotificationLog::allTenants()->whereKey($event->notification->logId)
                    ->update(['status' => 'sent', 'sent_at' => now()]);
            }
        });

        // Track last sign-in (shown in user administration)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            $event->user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => request()->ip(),
            ])->saveQuietly();
        });
    }
}
