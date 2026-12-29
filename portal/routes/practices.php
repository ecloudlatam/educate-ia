<?php

use App\Http\Controllers\PracticeController;
use App\Http\Controllers\RehearsalController;
use Illuminate\Support\Facades\Route;

Route::prefix('practica/{token}')->controller(PracticeController::class)->group(function () {
    Route::get('/', 'show')->name('practice.show');
    Route::post('/', 'enter')->middleware('throttle:6,1,cedula')->block(15, 15);
});

Route::prefix('practica/{token}/ensayo')->controller(RehearsalController::class)->group(function () {
    Route::get('/', 'demo')->name('practice.demo');
    Route::post('/voz', 'demoVoice')->middleware('throttle:6,1,practice-demo')->name('practice.demo.voice');
});
