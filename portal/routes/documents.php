<?php

use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::get('/biblioteca/documentos/{material}/lector', [TeacherController::class, 'bookReader'])
    ->whereNumber('material')->middleware('can:module.library')->name('library.reader');
Route::get('/biblioteca/imagenes/{image}', [TeacherController::class, 'bookImage'])->middleware('can:module.library')->name('library.image');
Route::get('/biblioteca/cuestionarios/{material}/pdf', [TeacherController::class, 'materialPdf'])->middleware('can:module.library')->name('library.questionnaire.pdf');
Route::get('/biblioteca/cuestionarios/{material}/docx', [TeacherController::class, 'materialDocx'])->middleware('can:module.library')->name('library.questionnaire.docx');
Route::get('/biblioteca/planes-estudio/{plan}/documentos/{message}/pdf', [TeacherController::class, 'studyPlanDocumentPdf'])
    ->whereNumber(['plan', 'message'])->middleware(['can:exams.manage', 'can:module.library'])->name('library.study-plan.document.pdf');
Route::get('/biblioteca/planes-estudio/{plan}/documentos/{message}/docx', [TeacherController::class, 'studyPlanDocumentDocx'])
    ->whereNumber(['plan', 'message'])->middleware(['can:exams.manage', 'can:module.library'])->name('library.study-plan.document.docx');
