<?php

use App\Http\Controllers\Api\V1\CompanyBillingController as Company;
use App\Http\Controllers\Api\V1\PlatformBillingController as Platform;
use App\Http\Controllers\Api\V1\PlatformAnalyticsController as Analytics;
use App\Http\Controllers\Api\V1\PlatformVehicleController as Vehicles;
use App\Http\Controllers\Api\V1\PlatformMarketplaceController as Marketplace;
use App\Http\Middleware\PlatformOperator;
use Illuminate\Support\Facades\Route;

Route::post('v1/billing/notifications/{environment}', [Company::class,'webhook'])
    ->whereIn('environment',['test','production']);
Route::post('v1/billing/native/notifications/apple',[\App\Http\Controllers\Api\V1\NativeStoreNotificationController::class,'apple'])->middleware('throttle:120,1');
Route::post('v1/billing/native/notifications/google-play',[\App\Http\Controllers\Api\V1\NativeStoreNotificationController::class,'google'])->middleware('throttle:120,1');
Route::prefix('v1')->middleware(['bearer.only','auth:api','session.current'])->group(function () {
    Route::get('billing/overview',[Company::class,'overview'])->name('api.v1.billing.overview');
    Route::get('billing/history',[Company::class,'history'])->name('api.v1.billing.history');
    Route::get('billing/native/catalog',[\App\Http\Controllers\Api\V1\NativeBillingController::class,'catalog'])->name('api.v1.billing.native.catalog')->middleware('throttle:repasse-admin-read');
    Route::post('billing/native/prepare',[\App\Http\Controllers\Api\V1\NativeBillingController::class,'prepare'])->name('api.v1.billing.native.prepare')->middleware('throttle:repasse-admin-write');
    Route::post('billing/native/recovery',[\App\Http\Controllers\Api\V1\NativeRecoveryController::class,'request'])->name('api.v1.billing.native.recovery')->middleware('throttle:repasse-admin-write');
    Route::post('billing/native/verify',[\App\Http\Controllers\Api\V1\NativeBillingController::class,'verify'])->name('api.v1.billing.native.verify')->middleware('throttle:repasse-admin-write');
    Route::post('billing/checkout',[Company::class,'checkout'])->name('api.v1.billing.checkout')->middleware('throttle:repasse-admin-write');
    Route::post('billing/subscriptions/{subscription}/cancel',[Company::class,'cancel'])->name('api.v1.billing.cancel')->middleware('throttle:repasse-admin-write');
    Route::prefix('platform')->middleware([PlatformOperator::class,'throttle:repasse-admin-write'])->group(function () {
        Route::get('mfa/status',[\App\Http\Controllers\Api\V1\PlatformMfaController::class,'status'])->name('platform.mfa.status');
        Route::post('mfa/enroll',[\App\Http\Controllers\Api\V1\PlatformMfaController::class,'enroll'])->name('platform.mfa.enroll');
        Route::post('mfa/confirm',[\App\Http\Controllers\Api\V1\PlatformMfaController::class,'confirm'])->name('platform.mfa.confirm');
        Route::post('mfa/unlock',[\App\Http\Controllers\Api\V1\PlatformMfaController::class,'unlock'])->name('platform.mfa.unlock');
        Route::post('mfa/lock',[\App\Http\Controllers\Api\V1\PlatformMfaController::class,'lock'])->name('platform.mfa.lock');
        Route::get('moderation/reports', [\App\Http\Controllers\Api\V1\PlatformModerationController::class, 'index']);
        Route::post('moderation/reports/{report}/resolve', [\App\Http\Controllers\Api\V1\PlatformModerationController::class, 'resolve']);
        Route::get('marketplace/listings', [Marketplace::class, 'index'])->name('platform.marketplace.index');
        Route::post('marketplace/listings/{listing}/review', [Marketplace::class, 'review'])
            ->whereNumber('listing')->name('platform.marketplace.review');
        Route::get('marketplace/reports', [Marketplace::class, 'reports'])->name('platform.marketplace.reports');
        Route::post('marketplace/reports/{report}/resolve', [Marketplace::class, 'resolveReport'])
            ->whereNumber('report')->name('platform.marketplace.reports.resolve');
        Route::get('capabilities', [\App\Http\Controllers\Api\V1\PlatformCapabilitiesController::class, 'show'])->name('platform.capabilities');
        Route::get('privacy/requests', [\App\Http\Controllers\Api\V1\PlatformPrivacyController::class, 'index']);
        Route::get('privacy/requests/{deletion}/preview', [\App\Http\Controllers\Api\V1\PlatformPrivacyController::class, 'preview'])->whereNumber('deletion');
        Route::get('health', [\App\Http\Controllers\Api\V1\PlatformHealthController::class, 'show']);
        Route::get('analytics/activation', [\App\Http\Controllers\Api\V1\PlatformActivationController::class, 'show']);
        Route::get('analytics/overview', [Analytics::class, 'overview']);
        Route::get('companies/{company}/360', [Analytics::class, 'company']);
        Route::get('users',[Platform::class,'users']);
        Route::get('workspaces', [\App\Http\Controllers\Api\V1\PlatformWorkspaceController::class, 'index']);
        Route::get('users/{user}/activity',[Platform::class,'userActivity']);
        Route::get('plans',[Platform::class,'plans']);
        Route::post('plans',[Platform::class,'save']);
        Route::put('plans/{plan}',[Platform::class,'save']);
        Route::get('plans/{plan}/impact',[Platform::class,'impact']);
        Route::get('companies',[Platform::class,'companies']);
        // Admin 2.0: additive, isolated console contracts.
        Route::prefix('console')->group(function () {
            Route::get('companies', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'companies']);
            Route::get('companies/{company}', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'company'])->whereNumber('company');
            Route::get('companies/{company}/users', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'companyUsers'])->whereNumber('company');
            Route::get('companies/{company}/vehicles', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'companyVehicles'])->whereNumber('company');
            Route::get('companies/{company}/roles', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'roles'])->whereNumber('company');
            Route::get('vehicles', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'vehicles']);
            Route::get('vehicles/{vehicle}/360', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'overview'])->whereNumber('vehicle');
            Route::post('vehicles/{vehicle}/access', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'grant'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/private', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'privateOverview'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/entries', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'entries'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/cash', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'cash'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/evidence', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'evidence'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/evidence/{evidence}/download', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'download'])->whereNumber('vehicle')->whereNumber('evidence');
            Route::get('vehicles/{vehicle}/societies', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'societies'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/movements', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'movements'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/tasks', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'tasks'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/history', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'history'])->whereNumber('vehicle');
            Route::get('vehicles/{vehicle}/audit', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'audit'])->whereNumber('vehicle');
            Route::patch('vehicles/{vehicle}/profile', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'update'])->whereNumber('vehicle');
            Route::post('vehicles/{vehicle}/entries/{entry}/void', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'voidEntry'])->whereNumber('vehicle')->whereNumber('entry');
            Route::post('vehicles/{vehicle}/evidence/{evidence}/archive', [\App\Http\Controllers\Api\V1\PlatformVehicleConsoleController::class, 'archiveEvidence'])->whereNumber('vehicle')->whereNumber('evidence');
            Route::delete('vehicles/{vehicle}', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'removeVehicle'])->whereNumber('vehicle');
            Route::get('companies/{company}/audit', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'companyAudit'])->whereNumber('company');
            Route::patch('companies/{company}', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'updateCompany'])->whereNumber('company');
            Route::get('users', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'users']);
            Route::get('users/{user}', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'user'])->whereNumber('user');
            Route::get('users/{user}/activity', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'activity'])->whereNumber('user');
            Route::get('users/{user}/vehicles', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'userVehicles'])->whereNumber('user');
            Route::get('users/{user}/audit', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'userAudit'])->whereNumber('user');
            Route::patch('users/{user}', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'updateUser'])->whereNumber('user');
            Route::patch('users/{user}/memberships/{company}/role', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'changeRole'])->whereNumber('user')->whereNumber('company');
            Route::post('users/{user}/memberships/{company}/revoke', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'revokeMembership'])->whereNumber('user')->whereNumber('company');
            Route::post('users/{user}/revoke-sessions', [\App\Http\Controllers\Api\V1\PlatformClientController::class, 'revokeSessions'])->whereNumber('user');
        });
        Route::put('companies/{company}/plan',[Platform::class,'migrateCompany']);
        Route::get('companies/{company}/billing',[Platform::class,'ledger']);
        Route::get('billing/native/recoveries',[\App\Http\Controllers\Api\V1\NativeRecoveryController::class,'index']);
        Route::post('billing/native/recoveries/{recovery}/archive',[\App\Http\Controllers\Api\V1\NativeRecoveryController::class,'archive'])->whereUuid('recovery');
        Route::get('billing/audit',[Platform::class,'audit']);
        Route::get('billing/settings',[Platform::class,'commercialSettings']);
        Route::put('billing/settings',[Platform::class,'updateCommercialSettings']);
        Route::post('companies/{company}/billing/{subscription}/reconcile',[Platform::class,'reconcile']);
        Route::get('gateways',[Platform::class,'gateways']);
        Route::get('vehicles',[Vehicles::class,'index']);
        Route::get('vehicles/{vehicle}/image',[Vehicles::class,'image']);
        Route::delete('vehicles/{vehicle}',[Vehicles::class,'destroy']);
        Route::get('vehicles/{vehicle}/history',[Vehicles::class,'history']);
        Route::put('gateways/{environment}',[Platform::class,'configure']);
        Route::post('gateways/{environment}/test',[Platform::class,'probe']);
    });
});
