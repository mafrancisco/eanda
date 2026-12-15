<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\LoginHistoryController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\BranchSwitchController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware('auth')->group(function () {
    Route::get('password/change', [ChangePasswordController::class, 'edit'])->name('password.change');
    Route::put('password/change', [ChangePasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.change.update');

    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::post('branch/switch', BranchSwitchController::class)->name('branch.switch');

    Route::get('customers/duplicates', [CustomerController::class, 'duplicates'])->name('customers.duplicates');
    Route::resource('customers', CustomerController::class);

    Route::prefix('admin')->name('admin.')->group(function () {
        Route::resource('branches', BranchController::class)->except(['show', 'destroy']);
        Route::patch('branches/{branch}/status', [BranchController::class, 'status'])->name('branches.status');

        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('users/{user}/status', [UserController::class, 'status'])->name('users.status');
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->middleware('throttle:10,1')->name('users.reset-password');

        Route::resource('roles', RoleController::class)->except(['show']);

        Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');
        Route::get('login-history', [LoginHistoryController::class, 'index'])->name('login-history.index');

        Route::get('settings/{group}', [SettingsController::class, 'edit'])
            ->whereIn('group', ['business', 'receipt', 'sales', 'operations'])->name('settings.edit');
        // POST so the logo can be sent as multipart form data.
        Route::post('settings/{group}', [SettingsController::class, 'update'])
            ->whereIn('group', ['business', 'receipt', 'sales', 'operations'])->name('settings.update');
    });
});

require __DIR__.'/settings.php';
