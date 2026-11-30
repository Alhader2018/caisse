<?php

use App\Http\Controllers\Api\SmsRelaisController;
use Illuminate\Support\Facades\Route;

// Relais des SMS de l'opérateur depuis le téléphone de chaque tête de pont (jeton Bearer).
// Limite comptée par jeton (voir AppServiceProvider) : plusieurs téléphones derrière la même IP
// de l'opérateur mobile ne se bloquent pas entre eux.
Route::middleware('throttle:sms-relais')->group(function () {
    Route::post('/sms-relais', [SmsRelaisController::class, 'store'])->name('api.sms-relais');
    Route::post('/sms-relais/ping', [SmsRelaisController::class, 'ping'])->name('api.sms-relais.ping');
});
