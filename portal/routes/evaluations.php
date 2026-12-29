<?php

use App\Http\Controllers\RehearsalController;
use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::post('/exams/{exam}/invite', [TeacherController::class, 'invite'])->middleware(['can:exams.manage', 'can:module.evaluations'])->name('exams.invite');
Route::post('/exams/{exam}/invite/email', [TeacherController::class, 'emailInvitation'])->middleware(['throttle:10,1', 'can:exams.manage', 'can:module.evaluations'])->name('exams.email');
Route::get('/attempts/report/pdf', [TeacherController::class, 'reportPdf'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.report.pdf');
Route::get('/attempts/{attempt}', [TeacherController::class, 'review'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.review');
Route::get('/attempts/{attempt}/pdf', [TeacherController::class, 'pdf'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.pdf');
Route::post('/attempts/{attempt}/transcript', [TeacherController::class, 'transcript'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.transcript');
Route::post('/attempts/{attempt}/grade', [TeacherController::class, 'grade'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.grade');

Route::middleware(['can:exams.manage', 'can:module.evaluations'])->prefix('evaluaciones/{exam}/simular')->controller(RehearsalController::class)->group(function () {
    Route::get('/', 'show')->name('rehearsal.show');
    Route::post('/voz', 'voice')->middleware('throttle:45,1,rehearsal')->name('rehearsal.voice');
});
