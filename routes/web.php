<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExceptionRequestController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

// Root redirect
Route::get('/', fn () => redirect()->route('dashboard'));

// -----------------------------------------------------------------------
// Authenticated routes
// -----------------------------------------------------------------------
Route::middleware(['auth', 'verified'])->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Exception Requests (core CRUD + lifecycle actions)
    Route::prefix('exceptions')->name('exceptions.')->group(function () {
        Route::get('/',           [ExceptionRequestController::class, 'index'])->name('index');
        Route::get('/create',     [ExceptionRequestController::class, 'create'])->name('create');
        Route::post('/',          [ExceptionRequestController::class, 'store'])->name('store');
        Route::get('/{exception}',[ExceptionRequestController::class, 'show'])->name('show');
        Route::get('/{exception}/edit',  [ExceptionRequestController::class, 'edit'])->name('edit');
        Route::put('/{exception}',       [ExceptionRequestController::class, 'update'])->name('update');
        Route::delete('/{exception}',    [ExceptionRequestController::class, 'destroy'])->name('destroy');
        Route::post('/{exception}/risk-override', [ExceptionRequestController::class, 'overrideRisk'])->name('risk-override');
        Route::put('/{exception}/watchers',        [ExceptionRequestController::class, 'updateWatchers'])->name('watchers.update');
        Route::post('/{exception}/archive',        [ExceptionRequestController::class, 'archive'])->name('archive');
        Route::post('/{exception}/periodic-review', [ExceptionRequestController::class, 'periodicReview'])->name('periodic-review');
        Route::post('/{exception}/attachments',                [ExceptionRequestController::class, 'storeAttachment'])->name('attachments.store');
        Route::get('/{exception}/attachments/{attachment}',    [ExceptionRequestController::class, 'downloadAttachment'])->name('attachments.show');
        // State transitions
        Route::post('/{exception}/submit', [ExceptionRequestController::class, 'submit'])->name('submit');
        Route::post('/{exception}/revoke', [ExceptionRequestController::class, 'revoke'])->name('revoke');
        Route::post('/{exception}/close',  [ExceptionRequestController::class, 'close'])->name('close');
        // Compensating controls
        Route::post('/{exception}/controls',                  [ExceptionRequestController::class, 'addControl'])->name('controls.store');
        Route::post('/{exception}/controls/{control}/verify', [ExceptionRequestController::class, 'verifyControl'])->name('controls.verify');
        // Break-glass post-hoc review
        Route::post('/{exception}/break-glass-review', [ExceptionRequestController::class, 'reviewBreakGlass'])->name('break-glass-review');
        // Extensions
        Route::post('/{exception}/extensions',                       [ExceptionRequestController::class, 'requestExtension'])->name('extensions.store');
        Route::post('/{exception}/extensions/{extension}/decide',    [ExceptionRequestController::class, 'decideExtension'])->name('extensions.decide');
    });

    // Approvals inbox + decisions
    Route::prefix('approvals')->name('approvals.')->group(function () {
        Route::get('/',                          [ApprovalController::class, 'index'])->name('index');
        Route::post('/{step}/decide',            [ApprovalController::class, 'decide'])->name('decide');
        Route::post('/{step}/delegate',          [ApprovalController::class, 'delegate'])->name('delegate');
    });

    // Audit portal
    Route::prefix('audit')->name('audit.')->group(function () {
        Route::get('/',        [AuditLogController::class, 'index'])->name('index');
        Route::get('/export',  [AuditLogController::class, 'export'])->name('export');
    });

    // Tenant administration (tenant_admin only)
    Route::prefix('admin')->name('admin.')->middleware('can:administer')->group(function () {
        Route::redirect('/', '/admin/users')->name('index');
        Route::get('/organization', [\App\Http\Controllers\Admin\OrganizationController::class, 'edit'])->name('organization.edit');
        Route::put('/organization', [\App\Http\Controllers\Admin\OrganizationController::class, 'update'])->name('organization.update');
        Route::put('/organization/security', [\App\Http\Controllers\Admin\OrganizationController::class, 'updateSecurity'])->name('organization.security');
        foreach ([
            'users'          => \App\Http\Controllers\Admin\UserController::class,
            'assets'         => \App\Http\Controllers\Admin\AssetController::class,
            'vendors'        => \App\Http\Controllers\Admin\VendorController::class,
            'business-units' => \App\Http\Controllers\Admin\BusinessUnitController::class,
        ] as $resource => $controller) {
            Route::get("/{$resource}",         [$controller, 'index'])->name("{$resource}.index");
            Route::post("/{$resource}",        [$controller, 'store'])->name("{$resource}.store");
            Route::put("/{$resource}/{id}",    [$controller, 'update'])->name("{$resource}.update")->whereUuid('id');
        }
        Route::get('/rules',            [\App\Http\Controllers\Admin\ApprovalRuleController::class, 'index'])->name('rules.index');
        Route::post('/rules',           [\App\Http\Controllers\Admin\ApprovalRuleController::class, 'store'])->name('rules.store');
        Route::put('/rules/{rule}',     [\App\Http\Controllers\Admin\ApprovalRuleController::class, 'update'])->name('rules.update');
        Route::delete('/rules/{rule}',  [\App\Http\Controllers\Admin\ApprovalRuleController::class, 'destroy'])->name('rules.destroy');
    });

    // Platform administration (platform_admin only)
    Route::prefix('platform')->name('platform.')->middleware('can:platform')->group(function () {
        Route::get('/tenants',      [\App\Http\Controllers\Platform\TenantController::class, 'index'])->name('tenants.index');
        Route::put('/tenants/{id}', [\App\Http\Controllers\Platform\TenantController::class, 'update'])->name('tenants.update')->whereUuid('id');
    });

    // Profile
    Route::get('/profile',    [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile',  [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Two-factor sign-in settings
    Route::post('/user/two-factor',                [\App\Http\Controllers\TwoFactorSettingsController::class, 'enable'])->name('two-factor.enable');
    Route::post('/user/two-factor/confirm',        [\App\Http\Controllers\TwoFactorSettingsController::class, 'confirm'])->name('two-factor.confirm');
    Route::post('/user/two-factor/recovery-codes', [\App\Http\Controllers\TwoFactorSettingsController::class, 'regenerateRecoveryCodes'])->name('two-factor.recovery-codes');
    Route::delete('/user/two-factor',              [\App\Http\Controllers\TwoFactorSettingsController::class, 'disable'])->name('two-factor.disable');
});

// Language for visitors who are not signed in
Route::post('/locale', function (\Illuminate\Http\Request $request) {
    $request->validate(['locale' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Http\Middleware\SetLocale::SUPPORTED))]]);
    $request->session()->put('locale', $request->input('locale'));
    $request->user()?->update(['locale' => $request->input('locale')]);

    return back();
})->name('locale.update');

require __DIR__ . '/auth.php';
