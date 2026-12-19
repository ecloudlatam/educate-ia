<?php

namespace App\Http\Controllers;

use App\Filament\Academic\Evaluations;
use App\Filament\Pages\Workspace;
use App\Services\OralSession;
use App\Services\PracticeLink;
use App\Services\Practices;
use Illuminate\Http\Request;

class RehearsalController extends Controller
{
    private function exam(Request $request, int $exam): object
    {
        return (new Practices($request->user()))->exams()->where('exams.id', $exam)->firstOrFail();
    }

    public function show(Request $request, int $exam)
    {
        $role = $request->user()->role;
        $page = $role === 'teacher' ? Workspace::class : Evaluations::class;

        return response()->view('rehearsal', [
            'exam' => $this->exam($request, $exam),
            'back' => $page::getUrl(panel: $role),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function voice(Request $request, int $exam)
    {
        $this->exam($request, $exam);

        return $this->session($exam);
    }

    public function demo(string $token)
    {
        PracticeLink::active($token);

        return response()->view('rehearsal', [
            'demo' => true,
            'exam' => (object) [
                'title' => 'Prueba de llamada',
                'syllabus' => 'Escucha una pregunta de ejemplo y responde en voz alta. Evita compartir datos personales.',
                'questions' => json_encode(['¿Qué actividad disfrutas en tu tiempo libre y por qué?'], JSON_THROW_ON_ERROR),
            ],
            'back' => route('practice.show', $token),
            'voiceUrl' => route('practice.demo.voice', $token),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function demoVoice(string $token)
    {
        PracticeLink::active($token);

        return $this->session();
    }

    private function session(?int $id = null)
    {
        return response()->json(app(OralSession::class)->open($id))->header('Cache-Control', 'private, no-store');
    }
}
