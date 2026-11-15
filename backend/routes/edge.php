<?php

use App\Http\Controllers\Edge\ActivateController;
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
    // T15: config, commands. T16: observations. T18: heartbeat. T19: clips. T24: flow.
});
