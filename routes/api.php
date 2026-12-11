<?php

use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\CompanySettingController;
use App\Http\Controllers\Api\V1\CrewController;
use App\Http\Controllers\Api\V1\FacilityController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\PublicScheduleController;
use App\Http\Controllers\Api\V1\PublicVehicleController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Controllers\Api\V1\VehicleTypeController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', function () {
        try {
            DB::connection()->getPdo();
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'status' => 'db_unavailable',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'status' => 'ok',
        ]);
    });

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::get('public/schedules', [PublicScheduleController::class, 'index'])->middleware('throttle:60,1');

    Route::get('public/vehicles', [PublicVehicleController::class, 'index'])->middleware('throttle:60,1');

    Route::get('public/company', [CompanySettingController::class, 'publicShow'])->middleware('throttle:60,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::prefix('vehicle-types')->group(function () {
            Route::get('/', [VehicleTypeController::class, 'index'])->middleware('permission:vehicle-types.view');
            Route::post('/', [VehicleTypeController::class, 'store'])->middleware('permission:vehicle-types.create');
            Route::get('{vehicleType}', [VehicleTypeController::class, 'show'])->middleware('permission:vehicle-types.view');
            Route::put('{vehicleType}', [VehicleTypeController::class, 'update'])->middleware('permission:vehicle-types.update');
            Route::delete('{vehicleType}', [VehicleTypeController::class, 'destroy'])->middleware('permission:vehicle-types.delete');
        });

        Route::prefix('vehicles')->group(function () {
            Route::get('/', [VehicleController::class, 'index'])->middleware('permission:vehicles.view');
            Route::post('/', [VehicleController::class, 'store'])->middleware('permission:vehicles.create');
            Route::get('{vehicle}', [VehicleController::class, 'show'])->middleware('permission:vehicles.view');
            Route::put('{vehicle}', [VehicleController::class, 'update'])->middleware('permission:vehicles.update');
            Route::delete('{vehicle}', [VehicleController::class, 'destroy'])->middleware('permission:vehicles.delete');
            Route::post('{vehicle}/attachments', [AttachmentController::class, 'storeForVehicle'])->middleware('permission:vehicles.update');
        });

        Route::prefix('crews')->group(function () {
            Route::get('/', [CrewController::class, 'index'])->middleware('permission:crews.view');
            Route::post('/', [CrewController::class, 'store'])->middleware('permission:crews.create');
            Route::get('{crew}', [CrewController::class, 'show'])->middleware('permission:crews.view');
            Route::put('{crew}', [CrewController::class, 'update'])->middleware('permission:crews.update');
            Route::delete('{crew}', [CrewController::class, 'destroy'])->middleware('permission:crews.delete');
            Route::post('{crew}/attachments', [AttachmentController::class, 'storeForCrew'])->middleware('permission:crews.update');
        });

        Route::prefix('schedules')->group(function () {
            Route::get('/', [ScheduleController::class, 'index'])->middleware('permission:schedules.view');
            Route::get('daily', [ScheduleController::class, 'daily'])->middleware('permission:schedules.view');
            Route::post('/', [ScheduleController::class, 'store'])->middleware('permission:schedules.create');
            Route::get('{schedule}', [ScheduleController::class, 'show'])->middleware('permission:schedules.view');
            Route::get('{schedule}/spj', [ScheduleController::class, 'spj'])->middleware('permission:bookings.view');
            Route::get('{schedule}/spj/pdf', [ScheduleController::class, 'spjPdf'])->middleware('permission:bookings.view');
            Route::put('{schedule}', [ScheduleController::class, 'update'])->middleware('permission:schedules.update');
            Route::delete('{schedule}', [ScheduleController::class, 'destroy'])->middleware('permission:schedules.delete');
        });

        Route::prefix('bookings')->group(function () {
            Route::get('/', [BookingController::class, 'index'])->middleware('permission:bookings.view');
            Route::post('/', [BookingController::class, 'store'])->middleware('permission:bookings.create');
            Route::get('{booking}', [BookingController::class, 'show'])->middleware('permission:bookings.view');
            Route::get('{booking}/kwitansi', [BookingController::class, 'kwitansi'])->middleware('permission:bookings.view');
            Route::get('{booking}/kwitansi/pdf', [BookingController::class, 'kwitansiPdf'])->middleware('permission:bookings.view');
            Route::post('bulk-settle', [BookingController::class, 'bulkSettle'])->middleware('permission:bookings.update');
            Route::post('{booking}/settle', [BookingController::class, 'settle'])->middleware('permission:bookings.update');
            Route::put('{booking}', [BookingController::class, 'update'])->middleware('permission:bookings.update');
            Route::delete('{booking}', [BookingController::class, 'destroy'])->middleware('permission:bookings.delete');
        });

        Route::prefix('facilities')->group(function () {
            Route::get('/', [FacilityController::class, 'index'])->middleware('permission:facilities.view');
            Route::post('/', [FacilityController::class, 'store'])->middleware('permission:facilities.create');
            Route::get('{facility}', [FacilityController::class, 'show'])->middleware('permission:facilities.view');
            Route::put('{facility}', [FacilityController::class, 'update'])->middleware('permission:facilities.update');
            Route::delete('{facility}', [FacilityController::class, 'destroy'])->middleware('permission:facilities.delete');
        });

        Route::prefix('users')->group(function () {
            Route::get('/', [UserController::class, 'index'])->middleware('permission:users.view');
            Route::post('/', [UserController::class, 'store'])->middleware('permission:users.create');
            Route::get('{user}', [UserController::class, 'show'])->middleware('permission:users.view');
            Route::put('{user}', [UserController::class, 'update'])->middleware('permission:users.update');
            Route::delete('{user}', [UserController::class, 'destroy'])->middleware('permission:users.delete');
        });

        Route::prefix('roles')->group(function () {
            Route::get('/', [RoleController::class, 'index'])->middleware('permission:roles.view');
            Route::post('/', [RoleController::class, 'store'])->middleware('permission:roles.create');
            Route::get('{role}', [RoleController::class, 'show'])->middleware('permission:roles.view');
            Route::put('{role}', [RoleController::class, 'update'])->middleware('permission:roles.update');
            Route::delete('{role}', [RoleController::class, 'destroy'])->middleware('permission:roles.delete');
        });

        Route::get('permissions', [RoleController::class, 'permissions'])->middleware('permission:roles.view');

        Route::get('analytics/overview', [AnalyticsController::class, 'overview'])->middleware('permission:analytics.view');

        Route::prefix('reports')->group(function () {
            Route::get('vehicles', [ReportController::class, 'vehicles'])->middleware('permission:analytics.view');
            Route::get('marketing', [ReportController::class, 'marketing'])->middleware('permission:analytics.view');
        });

        Route::prefix('media')->group(function () {
            Route::get('/', [MediaController::class, 'index'])->middleware('permission:media.view');
            Route::put('{attachment}', [MediaController::class, 'update'])->middleware('permission:media.update');
            Route::post('{attachment}/replace', [MediaController::class, 'replace'])->middleware('permission:media.update');
            Route::delete('{attachment}', [MediaController::class, 'destroy'])->middleware('permission:media.delete');
        });

        Route::prefix('settings')->group(function () {
            Route::get('public-schedule', [PublicScheduleController::class, 'settings'])->middleware('permission:schedules.update');
            Route::put('public-schedule', [PublicScheduleController::class, 'updateSettings'])->middleware('permission:schedules.update');

            Route::get('company', [CompanySettingController::class, 'show'])->middleware('permission:settings.update');
            Route::put('company', [CompanySettingController::class, 'update'])->middleware('permission:settings.update');
            Route::post('company/logo', [CompanySettingController::class, 'uploadLogo'])->middleware('permission:settings.update');
            Route::delete('company/logo', [CompanySettingController::class, 'deleteLogo'])->middleware('permission:settings.update');
            Route::post('company/admin-signature', [CompanySettingController::class, 'uploadAdminSignature'])->middleware('permission:settings.update');
            Route::delete('company/admin-signature', [CompanySettingController::class, 'deleteAdminSignature'])->middleware('permission:settings.update');
        });
    });

    Route::get('attachments/{attachment}/file', [AttachmentController::class, 'file'])
        ->name('attachments.file')
        ->middleware('signed');
});
