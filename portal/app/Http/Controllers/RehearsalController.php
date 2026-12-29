<?php

namespace App\Http\Controllers;

use App\Filament\Academic\Evaluations;
use App\Filament\Pages\Workspace;
use App\Http\Requests\Teaching\TeachingRequest;
use App\Teaching\Application\RehearsalDenied;
use App\Teaching\Application\RehearseExam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class RehearsalController extends Controller
{
    public function __construct(private RehearseExam $rehearsal) {}

    public function show(TeachingRequest $request, int $exam): Response
    {
        $role = $request->user()->role;
        $page = $role === 'teacher' ? Workspace::class : Evaluations::class;

        return response()->view('rehearsal', [
            'exam' => $this->rehearsal->exam($request->user(), $exam) ?? abort(404),
            'back' => $page::getUrl(panel: $role),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function voice(TeachingRequest $request, int $exam): JsonResponse
    {
        return $this->voiceResponse($this->rehearsal->voice($request->user(), $exam));
    }

    public function demo(string $token): Response
    {
        $exam = $this->rehearsal->demo($token, now()->timestamp);
        if ($exam instanceof RehearsalDenied) {
            $this->deny($exam);
        }

        return response()->view('rehearsal', [
            'demo' => true, 'exam' => $exam,
            'back' => route('practice.show', $token),
            'voiceUrl' => route('practice.demo.voice', $token),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function demoVoice(string $token): JsonResponse
    {
        return $this->voiceResponse($this->rehearsal->demoVoice($token, now()->timestamp));
    }

    private function voiceResponse(array|RehearsalDenied $result): JsonResponse
    {
        if ($result instanceof RehearsalDenied) {
            $this->deny($result);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    private function deny(RehearsalDenied $reason): never
    {
        match ($reason) {
            RehearsalDenied::Missing => abort(404),
            RehearsalDenied::Ended => abort(410, 'La convocatoria terminó.'),
            RehearsalDenied::VoiceUnavailable => abort(503,'No se pudo preparar la llamada de ElevenLabs.'),
        };
    }
}
