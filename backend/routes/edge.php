<?php

use App\Http\Controllers\Edge\ActivateController;
use App\Http\Controllers\Edge\ClipController;
use App\Http\Controllers\Edge\CommandController;
use App\Http\Controllers\Edge\ConfigController;
use App\Http\Controllers\Edge\FlowController;
use App\Http\Controllers\Edge\HeartbeatController;
use App\Http\Controllers\Edge\ObservationController;
use App\Http\Controllers\Edge\SnapshotController;
use Illuminate\Support\Facades\Route;

/*
| Edge API (/api/edge/v1, docs/03 section 10). Everything except `activate` is registered inside the `edge`
| middleware group (auth:edge, device/subscription gate, 600/min per device).
*/

Route::post('activate', ActivateController::class)->middleware('throttle:edge-activate');

Route::middleware('edge')->group(function () {
    Route::post('snapshots', [SnapshotController::class, 'create']);
    Route::post('snapshots/complete', [SnapshotController::class, 'complete']);
    Route::get('config', ConfigController::class);
    Route::get('commands', [CommandController::class, 'index']);
    Route::post('commands/{command}/result', [CommandController::class, 'result'])->whereNumber('command');
    Route::post('observations', [ObservationController::class, 'store']);
    Route::post('heartbeat', HeartbeatController::class);
    Route::post('clips', [ClipController::class, 'create']);
    Route::post('clips/{clip}/complete', [ClipController::class, 'complete'])->whereNumber('clip');
    Route::post('flow', [FlowController::class, 'store']);
});
