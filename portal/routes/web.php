<?php

use App\Http\Controllers\AdministrationController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\PracticeController;
use App\Http\Controllers\RehearsalController;
use App\Http\Controllers\RepresentativeInvitationController;
use App\Http\Controllers\TeacherController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing')->name('landing');
Route::redirect('/login', '/admin/login')->name('login');
Route::get('/representantes/{user}/activar/{token}', [RepresentativeInvitationController::class, 'show']);
Route::get('/mineru/source/{material}/{filename}', function (int $material, string $filename) {
    $row = \Illuminate\Support\Facades\DB::table('materials')->where('id', $material)->first(['parse_options']);
    $opts = $row && ! empty($row->parse_options) ? (json_decode((string) $row->parse_options, true) ?: []) : [];
    $expected = 'pending-uploads/'.$filename;
    abort_unless(($opts['pending_path'] ?? null) === $expected && \Illuminate\Support\Facades\Storage::disk('local')->exists($expected), 404);

    return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($expected));
})->whereNumber('material')->where('filename', '[a-f0-9-]+\.(pdf|docx)')->middleware('signed')->name('mineru.source');
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [AdministrationController::class, 'index'])->name('dashboard');
    Route::get('/teacher', [TeacherController::class, 'index'])->name('teacher.dashboard');
    Route::post('/institutions', [AdministrationController::class, 'institution'])->name('institutions.store');
    Route::post('/representatives/{user}/invite', [AdministrationController::class, 'resend'])->middleware('throttle:8,1,representative-invite')->name('representatives.resend');
    Route::post('/teachers/{user}', [AdministrationController::class, 'manageTeacher'])->middleware(['can:teachers.manage', 'throttle:15,1'])->name('teachers.manage');
    Route::post('/teachers', [AdministrationController::class, 'teacher'])->middleware('can:teachers.manage')->name('teachers.store');
    Route::post('/logout', [TeacherController::class, 'logout'])->name('logout');
    Route::post('/students', [TeacherController::class, 'student'])->middleware(['can:students.manage', 'can:module.student_groups'])->name('students.store');
    Route::post('/exams', [TeacherController::class, 'exam'])->middleware(['can:exams.manage', 'can:module.evaluations'])->name('exams.store');
    Route::post('/exams/{exam}/invite', [TeacherController::class, 'invite'])->middleware(['can:exams.manage', 'can:module.evaluations'])->name('exams.invite');
    Route::post('/exams/{exam}/invite/email', [TeacherController::class, 'emailInvitation'])->middleware(['throttle:10,1', 'can:exams.manage', 'can:module.evaluations'])->name('exams.email');
    Route::get('/attempts/report/pdf', [TeacherController::class, 'reportPdf'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.report.pdf');
    Route::get('/attempts/{attempt}', [TeacherController::class, 'review'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.review');
    Route::get('/attempts/{attempt}/pdf', [TeacherController::class, 'pdf'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.pdf');
    Route::post('/attempts/{attempt}/transcript', [TeacherController::class, 'transcript'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.transcript');
    Route::post('/attempts/{attempt}/grade', [TeacherController::class, 'grade'])->middleware(['can:attempts.review', 'can:module.evaluations'])->name('attempts.grade');
    Route::get('/biblioteca/documentos/{material}/lector', [TeacherController::class, 'bookReader'])
        ->whereNumber('material')->middleware('can:module.library')->name('library.reader');
    Route::get('/biblioteca/imagenes/{image}', [TeacherController::class, 'bookImage'])->middleware('can:module.library')->name('library.image');
    Route::get('/biblioteca/cuestionarios/{material}/pdf', [TeacherController::class, 'materialPdf'])->middleware('can:module.library')->name('library.questionnaire.pdf');
    Route::get('/biblioteca/cuestionarios/{material}/docx', [TeacherController::class, 'materialDocx'])->middleware('can:module.library')->name('library.questionnaire.docx');
    Route::get('/biblioteca/planes-estudio/{plan}/documentos/{message}/pdf', [TeacherController::class, 'studyPlanDocumentPdf'])
        ->whereNumber(['plan', 'message'])->middleware(['can:exams.manage', 'can:module.library'])->name('library.study-plan.document.pdf');
    Route::get('/biblioteca/planes-estudio/{plan}/documentos/{message}/docx', [TeacherController::class, 'studyPlanDocumentDocx'])
        ->whereNumber(['plan', 'message'])->middleware(['can:exams.manage', 'can:module.library'])->name('library.study-plan.document.docx');
});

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

Route::prefix('practica/{token}')->controller(PracticeController::class)->group(function () {
    Route::get('/', 'show')->name('practice.show');
    Route::post('/', 'enter')->middleware('throttle:6,1,cedula')->block(15, 15);
});

Route::prefix('practica/{token}/ensayo')->controller(RehearsalController::class)->group(function () {
    Route::get('/', 'demo')->name('practice.demo');
    Route::post('/voz', 'demoVoice')->middleware('throttle:6,1,practice-demo')->name('practice.demo.voice');
});

Route::middleware(['auth', 'can:exams.manage', 'can:module.evaluations'])->prefix('evaluaciones/{exam}/simular')->controller(RehearsalController::class)->group(function () {
    Route::get('/', 'show')->name('rehearsal.show');
    Route::post('/voz', 'voice')->middleware('throttle:45,1,rehearsal')->name('rehearsal.voice');
});
