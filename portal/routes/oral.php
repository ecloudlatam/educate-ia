<?php

use App\Http\Controllers\ExamController;
use Illuminate\Support\Facades\Route;

Route::prefix('oral/{token}')->middleware('throttle:oral')->group(function () {
    Route::get('/', [ExamController::class, 'show'])->name('oral.show');
    Route::post('/identity', [ExamController::class, 'identity'])->middleware('throttle:6,1,liveness')->block(35, 35);
    Route::post('/verify', [ExamController::class, 'verify'])->block(35, 35);
    Route::get('/state', [ExamController::class, 'state']);
    Route::post('/voice', [ExamController::class, 'voice'])->block(35, 35);
    Route::post('/confirm', [ExamController::class, 'confirm'])->block(35, 35);
    Route::post('/start', [ExamController::class, 'start'])->block(35, 35);
    Route::post('/camera-off', [ExamController::class, 'cameraOff'])->middleware('throttle:5,1,camera')->block(35, 35);
    Route::post('/infraction', [ExamController::class, 'infraction'])->middleware('throttle:15,1,infraction')->block(35, 35);
    Route::post('/presence', [ExamController::class, 'presence'])->block(35, 35);
});
