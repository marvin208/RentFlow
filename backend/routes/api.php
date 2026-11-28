<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminDatabaseBackupController;
use App\Http\Controllers\Api\AdminSystemSettingsController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FinancialController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PrivateFileController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RentalController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\RentFlowDashboardController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\TenantConcernController;
use App\Http\Controllers\Api\TenantRequirementController;
use App\Http\Controllers\Api\LandlordTenantController;
use App\Http\Controllers\Api\LandlordInactivityRecoveryController;
use App\Http\Controllers\Api\TrashController;
use Illuminate\Support\Facades\Route;

Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:10,1');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');
Route::post('/landlord-inactivity/recovery-request', [LandlordInactivityRecoveryController::class, 'requestRecovery'])->middleware('throttle:10,1');
Route::post('/landlord-inactivity/recover', [LandlordInactivityRecoveryController::class, 'recover'])->middleware('throttle:10,1');

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/register/landlord', [AuthController::class, 'registerLandlord'])->middleware('throttle:5,1');
    Route::post('/register/tenant', [AuthController::class, 'registerTenant'])->middleware('throttle:5,1');
    Route::post('/invitation/validate', [AuthController::class, 'validateInvitation'])->middleware('throttle:10,1');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::get('/me', [AuthController::class, 'me'])->middleware(['auth:sanctum', 'account.active', 'landlord.activity']);
});

Route::middleware(['auth:sanctum', 'account.active', 'password.change.required', 'landlord.activity'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->middleware('permission:notifications.view');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->middleware('permission:notifications.view');
    Route::get('/profile', [ProfileController::class, 'show'])->middleware('permission:profile.manage');
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('permission:profile.manage');
    Route::patch('/profile/password', [ProfileController::class, 'changePassword']);

    Route::prefix('admin')->middleware('role:administrator')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard'])->middleware('permission:admin.dashboard');
        Route::middleware('permission:announcements.publish.global')->group(function () {
            Route::get('/announcements', [AnnouncementController::class, 'adminIndex']);
            Route::post('/announcements', [AnnouncementController::class, 'adminStore']);
            Route::patch('/announcements/{announcement}', [AnnouncementController::class, 'adminUpdate']);
            Route::post('/announcements/{announcement}/archive', [AnnouncementController::class, 'adminArchive']);
            Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'adminDestroy']);
        });
        Route::get('/landlords', [AdminController::class, 'landlords'])->middleware('permission:users.view');
        Route::get('/tenants', [AdminController::class, 'tenants'])->middleware('permission:users.view');
        Route::get('/tenants/{tenantId}/registration-record', [AdminController::class, 'tenantRegistrationRecord'])->whereNumber('tenantId')->middleware('permission:users.view');
        Route::get('/landlord-inactivity/simulate', [AdminController::class, 'simulateLandlordInactivity'])->middleware('permission:settings.manage');
        Route::post('/landlord-inactivity/{landlordId}/extend', [AdminController::class, 'extendLandlordInactivityGrace'])->whereNumber('landlordId')->middleware('permission:users.manage');
        Route::post('/landlord-inactivity/{landlordId}/reactivate', [AdminController::class, 'reactivateLandlordInactivity'])->whereNumber('landlordId')->middleware('permission:users.manage');
        Route::get('/activities', [AdminController::class, 'activities'])->middleware('permission:audit.view');
        Route::get('/users', [AdminController::class, 'users'])->middleware('permission:users.view');
        Route::get('/users/{userId}', [AdminController::class, 'userDetails'])->whereNumber('userId')->middleware('permission:users.view');
        Route::patch('/users/{userId}', [AdminController::class, 'updateUser'])->whereNumber('userId')->middleware('permission:users.manage');
        Route::patch('/users/{userId}/status', [AdminController::class, 'updateUserStatus'])->whereNumber('userId')->middleware('permission:users.manage');
        Route::post('/users/{userId}/password-reset', [AdminController::class, 'resetUserPassword'])->whereNumber('userId')->middleware('permission:users.manage');
        Route::get('/permissions', [AdminController::class, 'permissions'])->middleware('permission:permissions.manage');
        Route::put('/permissions', [AdminController::class, 'updatePermissions'])->middleware('permission:permissions.manage');
        Route::get('/database-backups', [AdminDatabaseBackupController::class, 'index'])->middleware('permission:settings.manage');
        Route::post('/database-backups', [AdminDatabaseBackupController::class, 'store'])->middleware('permission:settings.manage');
        Route::get('/database-backups/{backup}/download', [AdminDatabaseBackupController::class, 'download'])->middleware('permission:settings.manage');
        Route::delete('/database-backups/{backup}', [AdminDatabaseBackupController::class, 'destroy'])->middleware('permission:settings.manage');
        Route::post('/database-backups/{backupId}/restore', [AdminDatabaseBackupController::class, 'restore'])->whereNumber('backupId')->middleware('permission:settings.manage');
        Route::get('/settings', [AdminSystemSettingsController::class, 'show'])->middleware('permission:settings.manage');
        Route::put('/settings', [AdminSystemSettingsController::class, 'update'])->middleware('permission:settings.manage');
        Route::post('/settings/system-date/reset', [AdminSystemSettingsController::class, 'resetSystemDate'])->middleware('permission:settings.manage');
    });

    Route::prefix('landlord')->middleware('role:landlord')->group(function () {
        Route::delete('/account', [LandlordTenantController::class, 'destroyAccount'])->middleware('permission:profile.manage');
        Route::get('/dashboard', [RentFlowDashboardController::class, 'landlord'])->middleware('permission:landlord.dashboard');
        Route::apiResource('rooms', RoomController::class)->only(['index', 'store', 'show', 'update'])->middleware('permission:landlord.rooms');
        Route::middleware('permission:landlord.rooms')->group(function () {
            Route::patch('/rooms/{room}/status', [RoomController::class, 'setStatus']);
            Route::post('/rooms/{room}/archive', [RoomController::class, 'archive']);
            Route::post('/rooms/{room}/restore', [RoomController::class, 'restore']);
        });
        Route::middleware('permission:landlord.tenants')->group(function () {
            Route::get('/rentals', [RentalController::class, 'index']);
            Route::post('/rentals', [RentalController::class, 'store']);
            Route::get('/rentals/{rental}/record', [RentalController::class, 'record']);
            Route::post('/rentals/{rental}/advance-deposit-required', [RentalController::class, 'setAdvanceDepositRequired']);
            Route::delete('/rentals/{rental}', [RentalController::class, 'archive']);
            Route::delete('/tenants/{tenantId}', [LandlordTenantController::class, 'destroy'])->whereNumber('tenantId');
            Route::get('/rentals/{rental}/invitation', [RentalController::class, 'invitationStatus']);
            Route::post('/rentals/{rental}/invitation', [RentalController::class, 'reissueInvitation']);
            Route::delete('/rentals/{rental}/invitation', [RentalController::class, 'revokeInvitation']);
            Route::post('/rentals/{rental}/cancel-pending-move-in', [RentalController::class, 'cancelPendingMoveIn']);
            Route::post('/rentals/{rental}/move-in', [RentalController::class, 'completeMoveIn']);
            Route::post('/rentals/{rental}/move-out', [RentalController::class, 'completeMoveOut']);
        });
        Route::middleware('permission:landlord.payments')->group(function () {
            Route::get('/payment-report', [FinancialController::class, 'report']);
            Route::post('/payments/cash', [FinancialController::class, 'recordCash']);
            Route::post('/payments/cash-bundle', [FinancialController::class, 'recordCashBundle']);
            Route::get('/payments/bundle-quote', [FinancialController::class, 'bundleQuote']);
            Route::post('/payments/{payment}/decision', [FinancialController::class, 'decide']);
            Route::post('/advance-usage/{usage}/decision', [FinancialController::class, 'decideAdvanceUse']);
        });
        Route::middleware('permission:landlord.announcements')->group(function () {
            Route::get('/announcements', [AnnouncementController::class, 'landlordIndex']);
            Route::post('/announcements', [AnnouncementController::class, 'landlordStore']);
            Route::post('/announcements/{announcement}/publish', [AnnouncementController::class, 'publish']);
            Route::post('/announcements/{announcement}/archive', [AnnouncementController::class, 'archive']);
            Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy']);
        });
        Route::middleware('permission:landlord.calendar')->group(function () {
            Route::get('/calendar', [CalendarController::class, 'landlord']);
            Route::put('/calendar/system-date', [CalendarController::class, 'saveSystemDate']);
        });
        Route::get('/reports', [ReportController::class, 'landlord'])->middleware('permission:landlord.reports');
        Route::middleware('permission:landlord.trash')->group(function () {
            Route::get('/trash', [TrashController::class, 'index']);
            Route::post('/trash/{type}/{id}/restore', [TrashController::class, 'restore'])->whereNumber('id');
            Route::delete('/trash/{type}/{id}', [TrashController::class, 'permanentlyDelete'])->whereNumber('id');
        });
        Route::middleware('permission:landlord.concerns')->group(function () {
            Route::get('/concerns', [TenantConcernController::class, 'landlordIndex']);
            Route::patch('/concerns/{concern}', [TenantConcernController::class, 'respond']);
            Route::delete('/concerns/{concern}', [TenantConcernController::class, 'destroy']);
        });
        Route::middleware('permission:landlord.requirements')->group(function () {
            Route::get('/requirements', [TenantRequirementController::class, 'index']);
            Route::put('/requirements', [TenantRequirementController::class, 'update']);
            Route::patch('/requirements/submissions/{submission}', [TenantRequirementController::class, 'review']);
        });
    });

    Route::prefix('tenant')->middleware('role:tenant')->group(function () {
        Route::get('/dashboard', [RentFlowDashboardController::class, 'tenant'])->middleware('permission:tenant.dashboard');
        Route::middleware('permission:tenant.rental')->group(function () {
            Route::get('/rentals', [FinancialController::class, 'myRentals']);
            Route::get('/charges', [FinancialController::class, 'tenantCharges']);
        });
        Route::middleware('permission:tenant.payments')->group(function () {
            Route::get('/payments', [FinancialController::class, 'tenantPayments']);
            Route::post('/payments', [FinancialController::class, 'submit']);
            Route::post('/payments/bundle', [FinancialController::class, 'submitBundle']);
            Route::post('/payments/{payment}/correction', [FinancialController::class, 'requestCorrection']);
        });
        Route::middleware('permission:tenant.advance')->group(function () {
            Route::get('/advance', [FinancialController::class, 'advanceOverview']);
            Route::post('/advance/usage', [FinancialController::class, 'requestAdvanceUse']);
        });
        Route::get('/security-deposit', [FinancialController::class, 'depositOverview'])->middleware('permission:tenant.security_deposit');
        Route::middleware('permission:tenant.announcements')->group(function () {
            Route::get('/announcements', [AnnouncementController::class, 'tenantIndex']);
            Route::post('/announcements/{announcement}/read', [AnnouncementController::class, 'tenantRead']);
        });
        Route::middleware('permission:tenant.concerns')->group(function () {
            Route::get('/concerns', [TenantConcernController::class, 'tenantIndex']);
            Route::post('/concerns', [TenantConcernController::class, 'store']);
        });
    });

    Route::get('/files/payment-submissions/{payment}', [PrivateFileController::class, 'submission'])->middleware('permission:payment.receipts.view,404');
});
