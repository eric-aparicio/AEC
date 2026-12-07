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

    // Profile
    Route::get('/profile',    [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile',  [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__ . '/auth.php';
