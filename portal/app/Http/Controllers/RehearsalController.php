<?php

namespace App\Http\Controllers;

use App\Filament\Academic\Evaluations;
use App\Filament\Pages\Workspace;
use App\Services\PracticeLink;
use App\Services\Practices;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

        return $this->session();
    }

    public function demo(string $token)
    {
        PracticeLink::active($token);

        return response()->view('rehearsal', [
            'demo' => true,
            'exam' => (object) [
                'title' => 'Prueba de llamada',
                'scenario' => 'Escucha una pregunta de ejemplo y responde en voz alta. Evita compartir datos personales.',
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

    private function session()
    {
        $error = 'La llamada no está disponible. Revisa la configuración de ElevenLabs o elige Vista previa de preguntas.';
        abort_unless(config('exam.internal_token'), 503, $error);
        try {
            $response = Http::withToken(config('exam.internal_token'))->acceptJson()->timeout(20)
                ->post(rtrim(config('exam.agents_url'), '/').'/session');
        } catch (ConnectionException) {
            abort(503, $error);
        }
        abort_unless($response->successful() && filled($response->json('signed_url')), 503, $error);

        return response()->json(['signed_url' => $response->json('signed_url'), 'binding' => Str::random(48)])->header('Cache-Control', 'private, no-store');
    }
}
