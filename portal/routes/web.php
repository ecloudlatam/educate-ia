<?php

use App\Http\Controllers\AdministrationController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\RepresentativeInvitationController;
use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing')->name('landing');
Route::redirect('/login', '/admin/login')->name('login');
Route::middleware('throttle:8,1,representative-activation')->group(function () {
    Route::get('/representantes/{user}/activar/{token}', [RepresentativeInvitationController::class, 'show'])->name('representatives.activation');
    Route::post('/representantes/{user}/activar/{token}', [RepresentativeInvitationController::class, 'activate'])->name('representatives.activate');
});
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [AdministrationController::class, 'index'])->name('dashboard');
    Route::get('/teacher', [TeacherController::class, 'index'])->name('teacher.dashboard');
    Route::post('/institutions', [AdministrationController::class, 'institution'])->name('institutions.store');
    Route::post('/representatives/{user}/invite', [AdministrationController::class, 'resend'])->middleware('throttle:8,1,representative-invite')->name('representatives.resend');
    Route::post('/teachers', [AdministrationController::class, 'teacher'])->middleware('can:teachers.manage')->name('teachers.store');
    Route::post('/logout', [TeacherController::class, 'logout'])->name('logout');
    Route::post('/students', [TeacherController::class, 'student'])->middleware('can:students.manage')->name('students.store');
    Route::post('/exams', [TeacherController::class, 'exam'])->middleware('can:exams.manage')->name('exams.store');
    Route::post('/exams/{exam}/invite', [TeacherController::class, 'invite'])->middleware('can:exams.manage')->name('exams.invite');
    Route::post('/exams/{exam}/invite/email', [TeacherController::class, 'emailInvitation'])->middleware('throttle:10,1')->middleware('can:exams.manage')->name('exams.email');
    Route::get('/attempts/{attempt}', [TeacherController::class, 'review'])->middleware('can:attempts.review')->name('attempts.review');
    Route::post('/attempts/{attempt}/transcript', [TeacherController::class, 'transcript'])->middleware('can:attempts.review')->name('attempts.transcript');
    Route::post('/attempts/{attempt}/grade', [TeacherController::class, 'grade'])->middleware('can:attempts.review')->name('attempts.grade');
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
