<?php

use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::post('/students', [TeacherController::class, 'student'])->middleware(['can:students.manage', 'can:module.student_groups'])->name('students.store');
