<?php

use App\Modules\Attendance\Controllers\Api\V1\AttendanceApiController;
use App\Modules\Attendance\Controllers\Api\V1\AttendanceConfigController;
use App\Modules\Attendance\Controllers\Api\V1\LegacyInputApiController;
use App\Modules\Attendance\Controllers\Api\V1\ManualSyncController;
use App\Modules\Attendance\Controllers\Api\V1\RawKehadiranController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['auth:sanctum'])->group(function () {

    // ========== RAW KEHADIRAN ==========

    Route::prefix('attendance/raw')->middleware('role:superadmin|hrmanager|manajemen')->group(function () {
        Route::get('/export', [RawKehadiranController::class, 'export'])
            ->name('attendance.raw.export');
        Route::get('/', [RawKehadiranController::class, 'index'])
            ->name('attendance.raw.index');
    });

    // ========== ATTENDANCE LOGS ==========

    Route::prefix('attendance/logs')->group(function () {

        // Cek Log endpoint
        Route::get('/cek', [\App\Modules\Attendance\Controllers\Api\V1\RawLogController::class, 'cekLog'])
            ->name('attendance.logs.cek');

        // Import endpoints (harus SEBELUM {batch} agar tidak konflik)
        Route::get('/import/template', [AttendanceApiController::class, 'template'])
            ->name('attendance.logs.import.template');
        Route::post('/import', [AttendanceApiController::class, 'import'])
            ->name('attendance.logs.import.store');
        Route::get('/import/status/{batch}', [AttendanceApiController::class, 'importStatus'])
            ->name('attendance.logs.import.status');

        // Stats
        Route::get('/stats', [AttendanceApiController::class, 'stats'])
            ->name('attendance.logs.stats');

        // Bin import (fingerprint machine)
        Route::post('/import-bin', [AttendanceApiController::class, 'importBin'])
            ->name('attendance.logs.import-bin');

        // CRUD
        Route::get('/', [AttendanceApiController::class, 'index'])
            ->name('attendance.logs.index');
        Route::delete('/batch/{batch}', [AttendanceApiController::class, 'deleteBatch'])
            ->name('attendance.logs.delete-batch');
    });


    // ========== ATTENDANCE PREPARE (Core: Sync, Lengkapi, Hitung Lembur, Lock) ==========

    Route::prefix('attendance/prepare')->group(function () {
        Route::post('/sync', [AttendanceApiController::class, 'prepareSync'])
            ->name('attendance.prepare.sync');
        Route::get('/list', [AttendanceApiController::class, 'prepareList'])
            ->name('attendance.prepare.list');
        Route::get('/stats', [AttendanceApiController::class, 'prepareStats'])
            ->name('attendance.prepare.stats');
        Route::get('overtime-employees', [AttendanceApiController::class, 'prepareOvertimeEmployees'])
            ->name('attendance.prepare.overtime-employees');
        Route::get('overtime-summary', [AttendanceApiController::class, 'prepareOvertimeSummary'])->name('attendance.prepare.overtime-summary');
        Route::get('overtime-summary/export', [AttendanceApiController::class, 'prepareOvertimeSummaryExport'])->name('attendance.prepare.overtime-summary.export');
        Route::get('overtime-navigation', [AttendanceApiController::class, 'prepareOvertimeNavigation'])->name('attendance.prepare.overtime-navigation');
        Route::get('overtime-detail/export', [AttendanceApiController::class, 'prepareOvertimeDetailExport'])->name('attendance.prepare.overtime-detail.export');
        Route::get('overtime-detail/export-all', [AttendanceApiController::class, 'prepareOvertimeDetailAllExport'])->name('attendance.prepare.overtime-detail.export-all');
        Route::get('overtime-roster/export', [AttendanceApiController::class, 'prepareRosterExport'])->name('attendance.prepare.overtime-roster.export');
        Route::get('overtime-roster-eo/export', [AttendanceApiController::class, 'employeeOvertimeRosterExport'])->name('attendance.prepare.overtime-roster-eo.export');
        Route::post('/lengkapi', [AttendanceApiController::class, 'prepareLengkapi'])
            ->name('attendance.prepare.lengkapi');
        Route::post('/auto-lengkapi', [AttendanceApiController::class, 'prepareAutoLengkapi'])
            ->name('attendance.prepare.auto-lengkapi');
        Route::post('/hitung-lembur', [AttendanceApiController::class, 'prepareHitungLembur'])
            ->name('attendance.prepare.hitung-lembur');
        Route::post('/lock', [AttendanceApiController::class, 'prepareLock'])
            ->name('attendance.prepare.lock');
        Route::post('/update-status-legacy', [AttendanceApiController::class, 'prepareUpdateStatusLegacy'])
            ->name('attendance.prepare.update-status-legacy');
        Route::get('/employee-groups', [AttendanceApiController::class, 'prepareEmployeeGroups'])
            ->name('attendance.prepare.employee-groups');
    });

    // ========== CONSECUTIVE DAYS — CRUD ==========

    Route::prefix('attendance/consecutive')->group(function () {
        Route::get('/', [AttendanceApiController::class, 'consecutiveList'])
            ->name('attendance.consecutive.list');
        Route::get('/export', [AttendanceApiController::class, 'consecutiveExport'])
            ->name('attendance.consecutive.export');
        Route::post('/', [AttendanceApiController::class, 'consecutiveStore'])
            ->name('attendance.consecutive.store');
        Route::put('/{id}', [AttendanceApiController::class, 'consecutiveUpdate'])
            ->name('attendance.consecutive.update');
        Route::delete('/{id}', [AttendanceApiController::class, 'consecutiveDestroy'])
            ->name('attendance.consecutive.destroy');
    });

    // ========== RESUME KEHADIRAN (Attendance Records) — ON_THE_FLY ==========

    Route::prefix('attendance/recap')->group(function () {
        Route::get('/', [AttendanceApiController::class, 'recapList'])
            ->name('attendance.recap.list');
        Route::get('/export', [AttendanceApiController::class, 'recapExport'])
            ->name('attendance.recap.export');
        Route::post('/save', [AttendanceApiController::class, 'recapSave'])
            ->name('attendance.recap.save');
    });

    // ========== ATTENDANCE CONFIGS — per-page settings ==========

    Route::prefix('attendance/configs')->group(function () {
        Route::get('/', [AttendanceConfigController::class, 'index'])
            ->name('attendance.configs.index');
        Route::get('/{page}', [AttendanceConfigController::class, 'show'])
            ->name('attendance.configs.show');
        Route::put('/{page}', [AttendanceConfigController::class, 'update'])
            ->name('attendance.configs.update');
    });

    // ========== MANUAL SYNC (Manual Detect) ==========

    Route::prefix('attendance/manual-sync')->group(function () {
        Route::get('/data', [ManualSyncController::class, 'getData'])
            ->name('attendance.manual-sync.data');
        Route::post('/save', [ManualSyncController::class, 'save'])
            ->name('attendance.manual-sync.save');
        Route::post('/push-prepare', [ManualSyncController::class, 'pushPrepare'])
            ->name('attendance.manual-sync.push-prepare');
    });

    // ========== INPUT DATA LAMA (absen_core Excel dari File Manager) ==========
    // Sumber berkasnya disk privat File Manager, jadi aksesnya dibatasi
    // superadmin — sama seperti modul File Manager itu sendiri.

    Route::prefix('attendance/legacy-input')->middleware(['role:superadmin'])->group(function () {
        Route::post('/preview', [LegacyInputApiController::class, 'preview'])
            ->name('attendance.legacy-input.preview');
        Route::post('/store', [LegacyInputApiController::class, 'store'])
            ->name('attendance.legacy-input.store');
    });

});
