<?php

use App\Http\Controllers\AdministrationController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [TeacherController::class, 'loginForm'])->name('login');
Route::post('/login', [TeacherController::class, 'login'])->middleware('throttle:8,1');
Route::middleware('auth')->group(function () {
    Route::get('/', [AdministrationController::class, 'index'])->name('dashboard');
    Route::get('/teacher', [TeacherController::class, 'index'])->name('teacher.dashboard');
    Route::post('/institutions', [AdministrationController::class, 'institution'])->name('institutions.store');
    Route::post('/teachers', [AdministrationController::class, 'teacher'])->name('teachers.store');
    Route::post('/logout', [TeacherController::class, 'logout'])->name('logout');
    Route::post('/students', [TeacherController::class, 'student'])->name('students.store');
    Route::post('/exams', [TeacherController::class, 'exam'])->name('exams.store');
    Route::post('/exams/{exam}/invite', [TeacherController::class, 'invite'])->name('exams.invite');
    Route::post('/exams/{exam}/invite/email', [TeacherController::class, 'emailInvitation'])->middleware('throttle:10,1')->name('exams.email');
    Route::get('/attempts/{attempt}', [TeacherController::class, 'review'])->name('attempts.review');
    Route::post('/attempts/{attempt}/transcript', [TeacherController::class, 'transcript'])->name('attempts.transcript');
    Route::post('/attempts/{attempt}/grade', [TeacherController::class, 'grade'])->name('attempts.grade');
});

Route::prefix('oral/{token}')->middleware('throttle:oral')->group(function () {
    Route::get('/', [ExamController::class, 'show'])->name('oral.show');
    Route::post('/identity', [ExamController::class, 'identity'])->middleware('throttle:6,1,liveness')->block(35, 35);
    Route::post('/verify', [ExamController::class, 'verify'])->block(35, 35);
    Route::get('/state', [ExamController::class, 'state']);
    Route::post('/voice', [ExamController::class, 'voice'])->block(35, 35);
    Route::post('/start', [ExamController::class, 'start'])->block(35, 35);
    Route::post('/presence', [ExamController::class, 'presence'])->block(35, 35);
});
