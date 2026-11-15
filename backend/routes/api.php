<?php

use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AiReportController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AnalyticsExportController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\Auth\PasswordController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorController;
use App\Http\Controllers\Api\V1\CameraController;
use App\Http\Controllers\Api\V1\CameraGeometryController;
use App\Http\Controllers\Api\V1\ClipController;
use App\Http\Controllers\Api\V1\EdgeDeviceController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\HallController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationRuleController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\PushTokenController;
use App\Http\Controllers\Api\V1\ShiftController;
use App\Http\Controllers\Api\V1\TableActionController;
use App\Http\Controllers\Api\V1\TableController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\VenueController;
use App\Http\Controllers\Api\V1\VenueSettingsController;
use App\Http\Controllers\Api\V1\ZoneController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class);

    // Public authentication endpoints (lockout/rate limits are enforced inside the controllers).
    Route::prefix('auth')->middleware('throttle:auth')->group(function () {
        Route::post('login', [LoginController::class, 'login']);
        Route::post('register', RegisterController::class);
        Route::post('two-factor/verify', [LoginController::class, 'verifyTwoFactor']);
        Route::post('password/forgot', [PasswordController::class, 'forgot']);
        Route::post('password/reset', [PasswordController::class, 'reset']);
    });

    // Public invitation endpoints (the token is the credential).
    Route::prefix('invitations')->middleware('throttle:auth')->group(function () {
        Route::get('{token}', [InvitationController::class, 'show']);
        Route::post('{token}/accept', [InvitationController::class, 'accept']);
    });

    // Authenticated, organization-independent
    Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('auth')->group(function () {
        Route::post('logout', [LoginController::class, 'logout']);
        Route::get('me', [MeController::class, 'show']);
        Route::patch('me', [MeController::class, 'update']);
        Route::post('two-factor/enable', [TwoFactorController::class, 'enable']);
        Route::post('two-factor/confirm', [TwoFactorController::class, 'confirm']);
        Route::delete('two-factor', [TwoFactorController::class, 'disable']);
    });

    // Super admin (docs/03 section 9): cross-tenant, no organization header.
    Route::middleware(['auth:sanctum', 'throttle:api', '2fa', 'can:admin'])->prefix('admin')->group(function () {
        Route::get('organizations', [AdminController::class, 'organizations']);
        Route::patch('organizations/{organization}', [AdminController::class, 'updateOrganization'])->whereNumber('organization');
        Route::get('edge-devices', [AdminController::class, 'devices']);
        Route::get('edge-devices/{device}/metrics', [AdminController::class, 'deviceMetrics'])->whereNumber('device');
        Route::post('edge-devices/{device}/commands', [AdminController::class, 'deviceCommand'])->whereNumber('device');
        Route::get('stats', [AdminController::class, 'stats']);
        Route::post('impersonate/{user}', [AdminController::class, 'impersonate'])->whereNumber('user');
    });

    // Push tokens belong to the user, not to an organization (docs/03 section 5).
    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::post('devices/push-token', [PushTokenController::class, 'store']);
        Route::delete('devices/push-token', [PushTokenController::class, 'destroy']);
    });

    // Tenant endpoints: the current organization is resolved by the `org` middleware before route binding.
    Route::middleware(['auth:sanctum', 'throttle:api', '2fa', 'org', 'org.active'])->group(function () {
        Route::get('organization', [OrganizationController::class, 'show']);
        Route::patch('organization', [OrganizationController::class, 'update']);

        Route::apiResource('venues', VenueController::class);
        Route::get('venues/{venue}/settings', [VenueSettingsController::class, 'showSettings']);
        Route::patch('venues/{venue}/settings', [VenueSettingsController::class, 'updateSettings']);
        Route::get('venues/{venue}/privacy', [VenueSettingsController::class, 'showPrivacy']);
        Route::patch('venues/{venue}/privacy', [VenueSettingsController::class, 'updatePrivacy']);

        Route::get('venues/{venue}/zones', [ZoneController::class, 'index']);
        Route::post('venues/{venue}/zones', [ZoneController::class, 'store']);
        Route::apiResource('zones', ZoneController::class)->only(['show', 'update', 'destroy']);

        Route::get('venues/{venue}/tables', [TableController::class, 'index']);
        Route::post('venues/{venue}/tables', [TableController::class, 'store']);
        Route::post('venues/{venue}/tables/bulk-layout', [TableController::class, 'bulkLayout']);
        Route::apiResource('tables', TableController::class)->only(['show', 'update', 'destroy']);

        Route::get('venues/{venue}/edge-devices', [EdgeDeviceController::class, 'index']);
        Route::post('venues/{venue}/edge-devices', [EdgeDeviceController::class, 'store']);
        Route::apiResource('edge-devices', EdgeDeviceController::class)->only(['show', 'update', 'destroy']);

        Route::middleware('plan.feature:clips')->group(function () {
            Route::get('venues/{venue}/clips', [ClipController::class, 'index']);
            Route::get('clips/{clip}', [ClipController::class, 'show']);
            Route::delete('clips/{clip}', [ClipController::class, 'destroy']);
        });

        Route::get('venues/{venue}/hall-state', [HallController::class, 'state']);
        Route::get('venues/{venue}/events', [EventController::class, 'events']);
        Route::get('venues/{venue}/sessions', [EventController::class, 'venueSessions']);
        Route::get('tables/{table}/sessions', [EventController::class, 'tableSessions']);
        Route::patch('tables/{table}/status', [TableActionController::class, 'setStatus']);
        Route::post('tables/{table}/service-started', [TableActionController::class, 'serviceStarted']);
        Route::post('tables/{table}/cleaned', [TableActionController::class, 'cleaned']);
        Route::post('tables/{table}/feedback', [TableActionController::class, 'feedback']);

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/{notification}/ack', [NotificationController::class, 'ack']);

        Route::get('venues/{venue}/notification-rules', [NotificationRuleController::class, 'index']);
        Route::post('venues/{venue}/notification-rules', [NotificationRuleController::class, 'store']);
        Route::apiResource('notification-rules', NotificationRuleController::class)->only(['show', 'update', 'destroy']);

        Route::get('venues/{venue}/shifts', [ShiftController::class, 'index']);
        Route::post('venues/{venue}/shifts/start', [ShiftController::class, 'start']);
        Route::post('shifts/{shift}/end', [ShiftController::class, 'end']);
        Route::put('shifts/{shift}/assignments', [ShiftController::class, 'assignments']);

        Route::get('venues/{venue}/cameras', [CameraController::class, 'index']);
        Route::post('venues/{venue}/cameras', [CameraController::class, 'store']);
        Route::apiResource('cameras', CameraController::class)->only(['show', 'update', 'destroy']);
        Route::get('cameras/{camera}/rois', [CameraGeometryController::class, 'rois']);
        Route::put('cameras/{camera}/rois', [CameraGeometryController::class, 'replaceRois']);
        Route::get('cameras/{camera}/areas', [CameraGeometryController::class, 'areas']);
        Route::put('cameras/{camera}/areas', [CameraGeometryController::class, 'replaceAreas']);
        Route::get('cameras/{camera}/snapshot', [CameraController::class, 'snapshot']);
        Route::post('cameras/{camera}/snapshot', [CameraController::class, 'requestSnapshot']);
        Route::post('cameras/{camera}/test', [CameraController::class, 'test']);

        // T26: analytics (venue_id is a query parameter)
        Route::prefix('analytics')->group(function () {
            Route::get('occupancy', [AnalyticsController::class, 'occupancy']);
            Route::get('hourly-profile', [AnalyticsController::class, 'hourlyProfile']);
            Route::get('waiting', [AnalyticsController::class, 'waiting']);
            Route::get('turnover', [AnalyticsController::class, 'turnover']);
            Route::get('flow', [AnalyticsController::class, 'flow']);
            Route::get('waiters', [AnalyticsController::class, 'waiters']);
            Route::get('forecast', [AnalyticsController::class, 'forecast']);
            Route::get('heatmap', [AnalyticsController::class, 'heatmap']);
            Route::get('export', AnalyticsExportController::class);
        });
        // T28: AI reports (feature `ai_reports` is checked in the controller, after the 404 and 403 checks)
        Route::prefix('ai-reports')->group(function () {
            Route::get('/', [AiReportController::class, 'index']);
            Route::post('generate', [AiReportController::class, 'generate']);
            Route::get('{ai_report}', [AiReportController::class, 'show'])->whereNumber('ai_report');
        });
        Route::post('invitations', [InvitationController::class, 'store']);
        Route::get('audit-logs', [AuditLogController::class, 'index']);
        Route::get('team', [TeamController::class, 'index']);
        Route::patch('team/{membership}', [TeamController::class, 'update']);
        Route::delete('team/{membership}', [TeamController::class, 'destroy']);
    });
});
