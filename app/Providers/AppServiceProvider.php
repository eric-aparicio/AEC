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

        // Share flash data with Inertia
        \Inertia\Inertia::share([
            'flash' => fn () => [
                'success' => session('success'),
                'error'   => session('error'),
            ],
            'auth' => fn () => [
                'user' => auth()->user()?->only('id', 'name', 'email', 'role', 'tenant_id'),
            ],
            'approvalsCount' => fn () => auth()->check()
                ? \App\Models\ApprovalStep::where('approver_id', auth()->id())
                                          ->where('state', 'pending')
                                          ->count()
                : 0,
        ]);
    }
}
