<?php

use App\Http\Controllers\Api\CertRenewController;
use App\Http\Controllers\Api\CheckinController;
use App\Http\Controllers\Api\EnrollController;
use App\Http\Controllers\Api\Ui\AgentsUiController;
use App\Http\Controllers\Api\Ui\AlertsUiController;
use App\Http\Controllers\Api\Ui\EnrollmentUiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('enroll', EnrollController::class)->middleware('throttle:10,1');
    Route::post('checkin', CheckinController::class)->middleware('agent');
    Route::post('cert/renew', CertRenewController::class)->middleware(['agent', 'throttle:5,60']);
});

Route::prefix('ui')->middleware('ui')->group(function () {
    Route::get('agents', [AgentsUiController::class, 'index']);
    Route::get('agents/{agent}', [AgentsUiController::class, 'show']);
    Route::post('agents/{agent}/watch', [AgentsUiController::class, 'watch']);
    Route::get('agents/{agent}/metrics', [AgentsUiController::class, 'metrics']);
    Route::post('agents/{agent}/commands', [AgentsUiController::class, 'queueCommand']);
    Route::post('agents/{agent}/revoke', [AgentsUiController::class, 'revoke']);

    Route::get('alerts', [AlertsUiController::class, 'index']);
    Route::post('alerts/{alert}/ack', [AlertsUiController::class, 'ack']);
    Route::post('rules', [AlertsUiController::class, 'storeRule']);
    Route::patch('rules/{rule}', [AlertsUiController::class, 'updateRule']);
    Route::delete('rules/{rule}', [AlertsUiController::class, 'destroyRule']);

    Route::get('enrollment', [EnrollmentUiController::class, 'index']);
    Route::post('enrollment/tokens', [EnrollmentUiController::class, 'issueToken']);
    Route::post('enrollment/tokens/{token}/revoke', [EnrollmentUiController::class, 'revokeToken']);
});
