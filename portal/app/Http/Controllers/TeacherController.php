<?php

namespace App\Http\Controllers;

use App\Documents\Application\ReadBookImage;
use App\Documents\Application\ReadDocument;
use App\Http\Requests\Teaching\ExamReportRequest;
use App\Http\Requests\Teaching\GradeAttemptRequest;
use App\Http\Requests\Teaching\InviteStudentRequest;
use App\Http\Requests\Teaching\ReadBookRequest;
use App\Http\Requests\Teaching\RegisterStudentRequest;
use App\Http\Requests\Teaching\TeachingRequest;
use App\Teaching\Application\ExportMaterials;
use App\Teaching\Application\ExportReports;
use App\Teaching\Application\InviteStudent;
use App\Teaching\Application\MailUnavailable;
use App\Teaching\Application\ManageTeaching;
use App\Teaching\Application\ReviewTeaching;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class TeacherController extends Controller
{
    public function __construct(
        private ManageTeaching $teaching,
        private ReviewTeaching $reviewTeaching,
        private InviteStudent $invitations,
    ) {}

    public function student(RegisterStudentRequest $request): RedirectResponse
    {
        $data = $request->validated();
        if (! $this->teaching->register((int) $request->user()->institution_id, $data)) {
            return back()->withErrors(['email' => 'El estudiante ya está registrado.']);
        }

        return back()->with('notice', 'Estudiante registrado.');
    }

    public function invite(InviteStudentRequest $request, int $exam): RedirectResponse
    {
        $invite = $this->invitations->execute($request->user(), $exam, (int) $request->validated('student'), email: false) ?? abort(404);

        return back()->with('invite', $invite['url']);
    }

    public function emailInvitation(InviteStudentRequest $request, int $exam): RedirectResponse
    {
        try {
            $invite = $this->invitations->execute($request->user(), $exam, (int) $request->validated('student'), email: true) ?? abort(404);
        } catch (MailUnavailable) {
            abort(503, 'Configura Resend para enviar invitaciones.');
        }

        ['url' => $url, 'sent' => $sent] = $invite;
        if (! $sent) {
            return back()->with('invite', $url)->withErrors(['mail' => 'El correo no salió. Puedes compartir este enlace.']);
        }

        return back()->with('notice', 'Invitación enviada.')->with('invite', $url);
    }

    public function review(TeachingRequest $request, int $attempt): View
    {

        return view('review', $this->teaching->review($request->user(), $attempt) ?? abort(404));
    }

    public function pdf(TeachingRequest $request, int $attempt, ExportReports $reports): Response
    {
        ['attempt' => $record,'binary' => $binary] = $reports->attempt($request->user(), $attempt) ?? abort(404);
        $slugTitle = Str::slug($record->title) ?: 'evaluacion';
        $slugName = Str::slug($record->name) ?: 'participante';
        $filename = "informe-{$slugTitle}-{$slugName}-{$record->id}.pdf";

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function reportPdf(ExamReportRequest $request, ExportReports $reports): Response
    {
        ['selectedGroup' => $selectedGroup,'selectedExam' => $selectedExam,'month' => $month,'cedula' => $cedula,'binary' => $binary] = $reports->consolidated($request->user(), $request->validated());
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

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function transcript(TeachingRequest $request, int $attempt): RedirectResponse
    {
        try {
            $done = $this->reviewTeaching->syncTranscript($request->user(), $attempt) ?? abort(404);
        } catch (\DomainException) {
            abort(409);
        }

        return back()->with('notice', $done ? 'Transcripciones actualizadas.' : 'Aún no hay resultados disponibles. Vuelve a intentarlo en unos minutos.');
    }

    public function grade(GradeAttemptRequest $request, int $attempt): RedirectResponse
    {
        $record = $request->record;
        $data = $request->validated();
        abort_unless($this->teaching->grade($record, $data), 409);

        return back()->with('notice', 'Calificación guardada.');
    }

    public function bookReader(ReadBookRequest $request, int $material, ReadDocument $reader): Response
    {
        $params = $request->validated();
        $view = $reader->execute(
            $material,
            trim($params['q'] ?? ''),
            isset($params['page']) ? (int) $params['page'] : null,
            (int) ($params['offset'] ?? 0)
        );

        abort_if($view === null, 404);

        return response()->view('library.reader', $view)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function bookImage(TeachingRequest $request, int $image, ReadBookImage $reader): Response
    {
        $file = $reader->execute($image);
        abort_if($file === null, 404);

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function materialPdf(TeachingRequest $request, int $material, ExportMaterials $export): Response
    {
        $answers = $request->boolean('answers');
        $file = $export->questionnaire($request->user(), $material, $answers, true) ?? abort(404);

        return $this->download($file, 'pdf', $answers, 'questionnaire');
    }

    public function materialDocx(TeachingRequest $request, int $material, ExportMaterials $export): Response
    {
        $answers = $request->boolean('answers');
        $file = $export->questionnaire($request->user(), $material, $answers, false) ?? abort(404);

        return $this->download($file, 'docx', $answers, 'questionnaire');
    }

    public function studyPlanDocumentPdf(TeachingRequest $request, int $plan, int $message, ExportMaterials $export): Response
    {
        $answers = $request->boolean('answers');
        $file = $export->plan($request->user(), $plan, $message, $answers, true) ?? abort(404);

        return $this->download($file, 'pdf', $answers, 'plan');
    }

    public function studyPlanDocumentDocx(TeachingRequest $request, int $plan, int $message, ExportMaterials $export): Response
    {
        $answers = $request->boolean('answers');
        $file = $export->plan($request->user(), $plan, $message, $answers, false) ?? abort(404);

        return $this->download($file, 'docx', $answers, 'plan');
    }

    private function download(array $file, string $extension, bool $answers, string $kind): Response
    {
        $slug = Str::slug((string) $file['title']) ?: ($kind === 'plan' ? 'documento-estudio' : 'cuestionario');
        $suffix = $answers ? 'clave-docente' : ($kind === 'plan' ? 'estudiante' : 'examen');

        return response($file['binary'], 200, [
            'Content-Type' => $extension === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$slug.'-'.$suffix.'.'.$extension.'"',
            'Cache-Control' => 'no-store']);
    }
}
