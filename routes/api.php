<?php

use App\Http\Controllers\Api\V1\EdojoEventController;
use App\Http\Controllers\Api\V1\ElpjEventController;
use App\Http\Middleware\VerifyEdojoIntegrationToken;
use App\Http\Middleware\VerifyElpjIntegrationToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware([VerifyElpjIntegrationToken::class, 'throttle:60,1'])->group(function (): void {
    Route::get('elpj/events', [ElpjEventController::class, 'index'])->name('api.v1.elpj.events.index');
    Route::get('elpj/events/{event}', [ElpjEventController::class, 'show'])->name('api.v1.elpj.events.show');
});

Route::prefix('v1/edojo')->middleware([VerifyEdojoIntegrationToken::class, 'throttle:60,1'])->group(function (): void {
    Route::get('events', [EdojoEventController::class, 'index'])->name('api.v1.edojo.events.index');
    Route::get('events/{slug}/scores', [EdojoEventController::class, 'scores'])->name('api.v1.edojo.events.scores');
});
