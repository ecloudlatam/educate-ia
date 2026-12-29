<?php

namespace App\Http\Controllers;

use App\Http\Requests\Oral\AttemptAccess;
use App\Http\Requests\Oral\CheckPresenceRequest;
use App\Http\Requests\Oral\ConfirmAnswerRequest;
use App\Http\Requests\Oral\ReportInfractionRequest;
use App\Http\Requests\Oral\StartAnswerRequest;
use App\Oral\Application\AccessExam;
use App\Oral\Application\CheckIdentity;
use App\Oral\Application\ExamConflict;
use App\Oral\Application\IdentityResult;
use App\Oral\Application\ObservePresence;
use App\Oral\Application\RunExam;
use App\Oral\Application\StartExamVoice;
use App\Proctoring\Application\ReportInfraction;
use App\Proctoring\Application\TrackIncidents;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ExamController extends Controller
{
    public function __construct(private CheckIdentity $identity, private RunExam $run, private AttemptAccess $access, private StartExamVoice $voice) {}

    public function show(Request $request, string $token, AccessExam $exam): View
    {
        $attempt = $this->access->resolve($request, $token, false);

        return view('oral', [...$exam->overview($attempt), 'base' => route('oral.show', $token)]);
    }

    public function identity(Request $request, string $token): JsonResponse
    {
        $attempt = $this->access->resolve($request, $token, false);
        $session = $this->identity->start($attempt) ?? abort(409);
        $request->session()->put('liveness.'.$attempt->id, $session['sessionId']);

        return response()->json($session)->header('Cache-Control', 'no-store');
    }

    public function verify(Request $request, string $token): JsonResponse
    {
        $attempt = $this->access->resolve($request, $token, false);
        $session = $request->session()->get('liveness.'.$attempt->id);
        $binding = Str::random(64);
        match ($this->identity->verify($attempt, $session, $binding)) {
            IdentityResult::MissingReference => abort(409, 'La foto de referencia no está disponible.'),
            IdentityResult::Rejected => abort(422, 'No pudimos verificar tu identidad. Inténtalo de nuevo.'),
            IdentityResult::Conflict => abort(409),
            IdentityResult::Verified => null,
        };
        $request->session()->put('oral.'.$attempt->id, $binding);
        $request->session()->forget('liveness.'.$attempt->id);

        return response()->json(['verified' => true]);
    }

    public function state(Request $request, string $token): JsonResponse
    {
        return response()->json($this->run->current($this->access->resolve($request, $token)));
    }

    public function voice(Request $request, string $token): JsonResponse
    {
        $attempt = $this->access->resolve($request, $token);
        try {
            $voice = $this->voice->execute($attempt) ?? abort(503, 'No se pudo preparar la llamada de ElevenLabs.');
        } catch (ExamConflict) {
            abort(409);
        }
        if (isset($voice['binding'])) {
            $request->session()->put('conversation.'.$attempt->id, ['binding' => $voice['binding'], 'issued' => now()->timestamp]);
        }

        return response()->json($voice)->header('Cache-Control', 'no-store');
    }

    public function start(StartAnswerRequest $request, string $token): JsonResponse
    {
        $attempt = $request->examAttempt;
        $data = $request->validated();
        $session = $request->session()->get('conversation.'.$attempt->id);
        abort_unless($session, 409);
        try {
            $state = $this->run->start($attempt, $data, $session);
        } catch (ExamConflict) {
            abort(409);
        }

        return response()->json($state);
    }

    public function confirm(ConfirmAnswerRequest $request, string $token): JsonResponse
    {
        $attempt = $request->examAttempt;
        $data = $request->validated();

        try {
            return response()->json($this->run->confirm($attempt, $data));
        } catch (ExamConflict) {
            abort(409);
        }
    }

    public function cameraOff(Request $request, string $token, TrackIncidents $tracker): JsonResponse
    {
        $attempt = $this->access->resolve($request, $token);
        abort_if($attempt->finished_at || $attempt->suspended_at, 409);
        $summary = $tracker->record($attempt, 'camera_off', now()->timestamp);

        return response()->json(['warning' => 'camera_off', ...$summary]);
    }

    public function infraction(ReportInfractionRequest $request, string $token, ReportInfraction $report): JsonResponse
    {
        $attempt = $request->examAttempt;
        $kind = $request->validated()['kind'];

        $key = 'infraction.'.$attempt->id;
        $now = now()->timestamp;
        $result = $report->execute($attempt, $kind, $request->session()->get($key, []), $now);
        if ($result['recorded']) {
            $request->session()->put($key, ['kind' => $kind, 'at' => $now]);
        }

        return response()->json($result);
    }

    public function presence(CheckPresenceRequest $request, string $token, ObservePresence $observe): JsonResponse
    {
        $attempt = $request->examAttempt;
        $key = 'presence.'.$attempt->id;
        $decision = $observe->execute($attempt, $request->file('frame')->get(), $request->session()->get($key, []), now()->timestamp);
        $request->session()->put($key, $decision['sample']);

        return response()->json($decision['response']);
    }
}
