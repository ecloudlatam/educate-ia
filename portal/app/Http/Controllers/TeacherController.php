<?php

namespace App\Http\Controllers;

use App\Filament\Pages\Workspace;
use App\Services\BookReader;
use App\Services\OralResults;
use App\Services\Practices;
use App\Services\ProctoringTracker;
use App\Services\QuestionnaireDocxExporter;
use App\Services\QuestionnaireFormatter;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Resend\Client;
use stdClass;

class TeacherController extends Controller
{
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function tenant(Request $request): int
    {
        abort_unless($request->user()->mayUseWorkspace('teacher') || $request->user()->mayUseWorkspace('representative'), 403);

        return (int) $request->user()->institution_id;
    }

    public function index(Request $request): RedirectResponse
    {
        $this->tenant($request);

        return new RedirectResponse(Workspace::getUrl(panel: $request->user()->role));
    }

    public function student(Request $request): RedirectResponse
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:255',
            'reference' => 'required|image|mimes:jpeg,png|max:4096',
        ]);
        if (DB::table('students')->where('institution_id', $tenant)->where('email', $data['email'])->exists()) {
            return back()->withErrors(['email' => 'El estudiante ya está registrado.']);
        }
        $reference = $request->file('reference')->store('references/'.$tenant, 'local');
        abort_unless($reference, 500);
        try {
            DB::table('students')->insert([
                'institution_id' => $tenant, 'name' => $data['name'], 'email' => $data['email'], 'reference' => $reference,
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($reference);

            throw $exception;
        }

        return back()->with('notice', 'Estudiante registrado.');
    }

    public function exam(Request $request): RedirectResponse
    {
        $tenant = $this->tenant($request);
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'syllabus' => 'required|string|max:4000',
            'questions_template' => 'required|integer',
            'rubric' => 'required|string|max:12000',
        ]);
        $content = (new Practices($request->user()))->callContent((int) $data['questions_template']);
        unset($data['questions_template']);
        DB::table('exams')->insert([
            ...$data,
            ...$content,
            'institution_id' => $tenant,
            'user_id' => $request->user()->id,
            'group_id' => (new Practices($request->user()))->resolveGroupId($request->input('group_id')),
        ]);

        return back()->with('notice', 'Evaluación creada.');
    }

    public function invite(Request $request, int $exam): RedirectResponse
    {
        [$url] = $this->createInvitation($request, $exam);

        return back()->with('invite', $url);
    }

    public function emailInvitation(Request $request, int $exam): RedirectResponse
    {
        abort_unless(config('services.resend.key') && config('services.resend.from'), 503, 'Configura Resend para enviar invitaciones.');
        [$url, $student] = $this->createInvitation($request, $exam);
        try {
            app(Client::class)->emails->send([
                'from' => config('services.resend.from'),
                'to' => [$student->email],
                'subject' => 'Tu evaluación oral',
                'text' => "Abre este enlace para dar tu evaluación oral. Vence en 48 horas.\n\n".$url,
            ]);
        } catch (\Throwable $exception) {
            logger()->warning('Resend no pudo enviar una invitación.', ['error' => $exception::class]);

            return back()->with('invite', $url)->withErrors(['mail' => 'El correo no salió. Puedes compartir este enlace.']);
        }

        return back()->with('notice', 'Invitación enviada.')->with('invite', $url);
    }

    private function createInvitation(Request $request, int $exam): array
    {
        $tenant = $this->tenant($request);
        abort_unless(Practices::applyScope(DB::table('exams'), $request->user(), 'exams')->where('exams.id', $exam)->exists(), 404);
        $data = $request->validate(['student' => 'required|integer']);
        $student = DB::table('students')->where('institution_id', $tenant)->find($data['student']);
        abort_unless($student, 404);

        $token = Str::random(64);
        DB::table('attempts')->insert([
            'exam_id' => $exam, 'student_id' => $student->id, 'token_hash' => hash('sha256', $token),
            'created_at' => now()->timestamp, 'expires_at' => now()->addDays(2)->timestamp,
        ]);

        return [route('oral.show', $token), $student];
    }

    private function ownedAttempt(Request $request, int $attempt): stdClass
    {
        $this->tenant($request);
        $query = DB::table('attempts')
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->join('institutions', 'exams.institution_id', '=', 'institutions.id')
            ->leftJoin('groups', 'exams.group_id', '=', 'groups.id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id')
            ->where('attempts.id', $attempt);
        Practices::applyScope($query, $request->user(), 'exams');
        $record = $query->first([
            'attempts.*',
            'exams.rubric',
            'exams.expected',
            'exams.questions',
            'exams.syllabus',
            'exams.title',
            'groups.name as group_name',
            'institutions.name as institution_name',
            'students.email as student_email',
            DB::raw('coalesce(attempts.participant,students.name) as name'),
        ]);
        abort_unless($record, 404);

        return $record;
    }

    public function review(Request $request, int $attempt): View
    {
        return view('review', [
            'attempt' => $this->ownedAttempt($request, $attempt),
            'calls' => DB::table('oral_calls')->where('attempt_id', $attempt)->orderBy('started_at')->pluck('started_at'),
            'answers' => DB::table('answers')->where('attempt_id', $attempt)->orderBy('position')->get(),
            'warnings' => DB::table('camera_warnings')->where('attempt_id', $attempt)->orderBy('observed_at')->get(),
        ]);
    }

    public function pdf(Request $request, int $attempt, ProctoringTracker $tracker): Response
    {
        $record = $this->ownedAttempt($request, $attempt);
        $answers = DB::table('answers')->where('attempt_id', $attempt)->orderBy('position')->get();
        $warnings = DB::table('camera_warnings')->where('attempt_id', $attempt)->orderBy('observed_at')->get();

        $html = view('reports.attempt-pdf', [
            'attempt' => $record,
            'answers' => $answers,
            'warnings' => $warnings,
            'maxStrikes' => $tracker->maxStrikes(),
            'generatedAt' => now()->timezone('America/Guayaquil'),
        ])->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $slugTitle = Str::slug($record->title) ?: 'evaluacion';
        $slugName = Str::slug($record->name) ?: 'participante';
        $filename = "informe-{$slugTitle}-{$slugName}-{$record->id}.pdf";

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function reportPdf(Request $request, ProctoringTracker $tracker): Response
    {
        $tenant = $this->tenant($request);
        $filters = $request->validate([
            'cedula' => ['nullable', 'string', 'max:32'],
            'month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'exam_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:all,finished,suspended,pending'],
        ]);

        $tz = 'America/Guayaquil';
        $cedula = trim((string) ($filters['cedula'] ?? ''));
        $month = $filters['month'] ?? null;
        $examId = isset($filters['exam_id']) && $filters['exam_id'] !== '' ? (int) $filters['exam_id'] : null;
        $groupId = isset($filters['group_id']) && $filters['group_id'] !== '' ? (int) $filters['group_id'] : null;
        $status = $filters['status'] ?? 'all';

        $dateExpr = 'coalesce(attempts.created_at, attempts.finished_at, attempts.suspended_at, attempts.verified_at, attempts.expires_at)';

        $query = DB::table('attempts')
            ->join('exams', 'attempts.exam_id', '=', 'exams.id')
            ->join('institutions', 'exams.institution_id', '=', 'institutions.id')
            ->leftJoin('groups', 'exams.group_id', '=', 'groups.id')
            ->leftJoin('students', 'attempts.student_id', '=', 'students.id');
        Practices::applyScope($query, $request->user(), 'exams');

        if ($cedula !== '') {
            $query->where('attempts.participant_id', 'like', '%'.$cedula.'%');
        }
        if ($examId) {
            $query->where('attempts.exam_id', $examId);
        }
        if ($groupId) {
            $query->where('exams.group_id', $groupId);
        }
        if ($month) {
            $start = Carbon::createFromFormat('Y-m', $month, $tz)->startOfMonth()->timestamp;
            $end = Carbon::createFromFormat('Y-m', $month, $tz)->endOfMonth()->timestamp;
            $query->whereRaw("{$dateExpr} between ? and ?", [$start, $end]);
        }
        if ($status === 'suspended') {
            $query->whereNotNull('attempts.suspended_at');
        } elseif ($status === 'finished') {
            $query->whereNotNull('attempts.finished_at')->whereNull('attempts.suspended_at');
        } elseif ($status === 'pending') {
            $query->whereNull('attempts.finished_at')->whereNull('attempts.suspended_at');
        }

        $attempts = $query
            ->orderByDesc(DB::raw($dateExpr))
            ->orderByDesc('attempts.id')
            ->get([
                'attempts.*',
                'exams.title',
                'exams.syllabus',
                'groups.name as group_name',
                'institutions.name as institution_name',
                'students.email as student_email',
                DB::raw('coalesce(attempts.participant, students.name) as name'),
                DB::raw("{$dateExpr} as effective_at"),
            ]);

        $attemptIds = $attempts->pluck('id')->all();
        $warningsByAttempt = $attemptIds
            ? DB::table('camera_warnings')
                ->whereIn('attempt_id', $attemptIds)
                ->orderBy('observed_at')
                ->get()
                ->groupBy('attempt_id')
            : collect();

        $institution = DB::table('institutions')->find($tenant);
        $selectedExam = $examId
            ? DB::table('exams')->where('institution_id', $tenant)->find($examId, ['id', 'title', 'syllabus'])
            : null;
        $selectedGroup = $groupId
            ? DB::table('groups')->where('institution_id', $tenant)->find($groupId, ['id', 'name'])
            : null;

        $html = view('reports.consolidated-pdf', [
            'institution' => $institution,
            'attempts' => $attempts,
            'warningsByAttempt' => $warningsByAttempt,
            'selectedExam' => $selectedExam,
            'selectedGroup' => $selectedGroup,
            'filters' => [
                'cedula' => $cedula,
                'month' => $month,
                'status' => $status,
            ],
            'maxStrikes' => $tracker->maxStrikes(),
            'generatedAt' => now()->timezone($tz),
        ])->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $parts = ['reporte-evaluaciones'];
        if ($selectedGroup) {
            $parts[] = Str::slug($selectedGroup->name) ?: 'grupo';
        }
        if ($selectedExam) {
            $parts[] = Str::slug($selectedExam->title) ?: 'escenario';
        }
        if ($month) {
            $parts[] = $month;
        }
        if ($cedula !== '') {
            $parts[] = Str::slug($cedula);
        }
        $filename = implode('-', $parts).'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function transcript(Request $request, int $attempt): RedirectResponse
    {
        abort_unless($this->ownedAttempt($request, $attempt)->finished_at, 409);
        $done = app(OralResults::class)->sync($attempt);

        return back()->with('notice', $done ? 'Transcripciones actualizadas.' : 'Aún no hay resultados disponibles. Vuelve a intentarlo en unos minutos.');
    }

    public function grade(Request $request, int $attempt): RedirectResponse
    {
        abort_unless($this->ownedAttempt($request, $attempt)->finished_at, 409);
        $data = $request->validate(['grade' => 'required|integer|min:0|max:100', 'feedback' => 'nullable|string|max:12000']);
        DB::table('attempts')->where('id', $attempt)->update($data);

        return back()->with('notice', 'Calificación guardada.');
    }

    public function bookReader(Request $request, int $material, BookReader $reader): Response
    {
        $this->tenant($request);
        $scope = DB::table('materials')->where('id', $material)->where('kind', 'questions');
        Practices::applyScope($scope, $request->user(), 'materials');
        $book = $scope->firstOrFail();
        $params = $request->validate([
            'q' => 'nullable|string|max:160', 'page' => 'nullable|integer|min:1', 'offset' => 'nullable|integer|min:0',
        ]);
        $view = $reader->read($material, trim($params['q'] ?? ''), isset($params['page']) ? (int) $params['page'] : null,
            (int) ($params['offset'] ?? 0));

        return response()->view('library.reader', ['book' => $book] + $view)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function bookImage(Request $request, int $image): Response
    {
        $this->tenant($request);
        $query = DB::table('book_images')
            ->join('materials', 'materials.id', '=', 'book_images.material_id')
            ->where('book_images.id', $image);
        Practices::applyScope($query, $request->user(), 'materials');
        $record = $query->first(['book_images.*']);
        abort_unless($record && Storage::disk('local')->exists($record->storage_path), 404);

        return response(Storage::disk('local')->get($record->storage_path), 200, [
            'Content-Type' => $record->mime_type ?: 'image/png',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function materialPdf(Request $request, int $material, QuestionnaireFormatter $formatter): Response
    {
        $tenant = $this->tenant($request);
        $query = DB::table('materials')
            ->join('institutions', 'materials.institution_id', '=', 'institutions.id')
            ->join('users', 'materials.user_id', '=', 'users.id')
            ->leftJoin('groups', 'materials.group_id', '=', 'groups.id')
            ->where('materials.id', $material)
            ->where('materials.kind', 'questions')
            ->where('materials.usage_mode', 'physical_exam');
        Practices::applyScope($query, $request->user(), 'materials');

        $record = $query->first([
            'materials.*',
            'institutions.name as institution_name',
            'users.name as author_name',
            'groups.name as group_name',
        ]);
        abort_unless($record, 404);

        $includeAnswers = $request->boolean('answers');
        $items = $formatter->items($record, embedImagesForPdf: true);

        $html = view('reports.questionnaire-pdf', [
            'material' => $record,
            'items' => $items,
            'includeAnswers' => $includeAnswers,
            'generatedAt' => now()->timezone('America/Guayaquil'),
        ])->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $slug = Str::slug($record->title) ?: 'cuestionario';
        $suffix = $includeAnswers ? 'clave-docente' : 'examen';
        $filename = "{$slug}-{$suffix}.pdf";

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function materialDocx(
        Request $request,
        int $material,
        QuestionnaireFormatter $formatter,
        QuestionnaireDocxExporter $exporter,
    ): Response {
        $this->tenant($request);
        $query = DB::table('materials')
            ->join('institutions', 'materials.institution_id', '=', 'institutions.id')
            ->join('users', 'materials.user_id', '=', 'users.id')
            ->leftJoin('groups', 'materials.group_id', '=', 'groups.id')
            ->where('materials.id', $material)
            ->where('materials.kind', 'questions')
            ->where('materials.usage_mode', 'physical_exam');
        Practices::applyScope($query, $request->user(), 'materials');

        $record = $query->first([
            'materials.*',
            'institutions.name as institution_name',
            'users.name as author_name',
            'groups.name as group_name',
        ]);
        abort_unless($record, 404);

        $includeAnswers = $request->boolean('answers');
        $items = $formatter->items($record, embedImagesForPdf: false);
        $binary = $exporter->render($items, [
            'title' => (string) $record->title,
            'institution' => (string) $record->institution_name,
            'group' => $record->group_name ? (string) $record->group_name : null,
            'include_answers' => $includeAnswers,
        ]);

        $slug = Str::slug($record->title) ?: 'cuestionario';
        $suffix = $includeAnswers ? 'clave-docente' : 'examen';
        $filename = "{$slug}-{$suffix}.docx";

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function studyPlanDocumentPdf(
        Request $request,
        int $plan,
        int $message,
        \App\Services\StudyPlanDocumentExporter $exporter,
    ): Response {
        [$studyPlan, $document, $institutionName] = $this->resolveStudyPlanDocument($request, $plan, $message);
        $includeAnswers = $request->boolean('answers');

        $binary = $exporter->renderPdf($document, [
            'institution' => $institutionName,
            'author' => (string) $request->user()->name,
            'material_id' => (int) $studyPlan->material_id,
            'include_answers' => $includeAnswers,
        ]);

        $slug = Str::slug((string) ($document['title'] ?? $studyPlan->title)) ?: 'documento-estudio';
        $suffix = $includeAnswers ? 'clave-docente' : 'estudiante';

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$slug.'-'.$suffix.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function studyPlanDocumentDocx(
        Request $request,
        int $plan,
        int $message,
        \App\Services\StudyPlanDocumentExporter $exporter,
    ): Response {
        [$studyPlan, $document, $institutionName] = $this->resolveStudyPlanDocument($request, $plan, $message);
        $includeAnswers = $request->boolean('answers');

        $binary = $exporter->renderDocx($document, [
            'institution' => $institutionName,
            'author' => (string) $request->user()->name,
            'material_id' => (int) $studyPlan->material_id,
            'include_answers' => $includeAnswers,
        ]);

        $slug = Str::slug((string) ($document['title'] ?? $studyPlan->title)) ?: 'documento-estudio';
        $suffix = $includeAnswers ? 'clave-docente' : 'estudiante';

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$slug.'-'.$suffix.'.docx"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @return array{0: \App\Models\StudyPlan, 1: array<string, mixed>, 2: string}
     */
    private function resolveStudyPlanDocument(Request $request, int $planId, int $messageId): array
    {
        $tenant = $this->tenant($request);
        $user = $request->user();

        $studyPlan = \App\Models\StudyPlan::query()
            ->where('id', $planId)
            ->where('institution_id', $tenant)
            ->when($user->role === 'teacher', fn ($q) => $q->where('user_id', $user->id))
            ->first();
        abort_unless($studyPlan, 404);

        $msg = \App\Models\StudyPlanMessage::query()
            ->where('id', $messageId)
            ->where('study_plan_id', $studyPlan->id)
            ->first();
        $document = is_array($msg?->meta['document'] ?? null) ? $msg->meta['document'] : null;
        abort_unless($document !== null, 404);

        $institutionName = (string) (DB::table('institutions')->where('id', $tenant)->value('name') ?: 'Educa IA');

        return [$studyPlan, $document, $institutionName];
    }
}
