<?php

namespace App\Http\Controllers;

use App\Services\OralSession;
use App\Services\ProctoringTracker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;

class ExamController extends Controller
{
    private function service(string $name): PendingRequest
    {
        abort_unless(config('exam.internal_token'), 503, 'Falta configurar los servicios del examen.');

        return Http::baseUrl(config("exam.{$name}_url"))
            ->withToken(config('exam.internal_token'))->acceptJson()->timeout(25);
    }

    private function attempt(Request $request, string $token, bool $verified = true): stdClass
    {
        $attempt = DB::table('attempts')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($attempt && $attempt->expires_at > now()->timestamp, 404);
        if ($attempt->practice_link_id) {
            abort_unless($attempt->participant && $attempt->browser_binding && DB::table('practice_links')->where('id', $attempt->practice_link_id)->whereNull('revoked_at')->exists(), 403);
        }
        if ($attempt->browser_binding) {
            $binding = $request->session()->get('oral.'.$attempt->id, '');
            abort_unless(hash_equals($attempt->browser_binding, hash('sha256', $binding)), 403);
        }
        abort_if($verified && ! $attempt->verified_at && ! $attempt->practice_link_id, 403);

        return $attempt;
    }

    public function show(Request $request, string $token, ProctoringTracker $tracker): View
    {
        $attempt = $this->attempt($request, $token, false);
        $proctoring = $tracker->summary($attempt);

        return view('oral', [
            'exam' => DB::table('exams')->find($attempt->exam_id),
            'base' => route('oral.show', $token),
            'verified' => (bool) ($attempt->verified_at || $attempt->practice_link_id),
            'publicPractice' => (bool) $attempt->practice_link_id,
            'participant' => $attempt->participant,
            'participantId' => $attempt->participant_id,
            'proctoring' => $proctoring,
        ]);
    }

    public function identity(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attempt($request, $token, false);
        abort_if($attempt->verified_at || $attempt->practice_link_id, 409);
        $session = $this->service('vision')->post('/identity/session')->throw()->json();
        $request->session()->put('liveness.'.$attempt->id, $session['sessionId']);

        return response()->json($session)->header('Cache-Control', 'no-store');
    }

    public function verify(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attempt($request, $token, false);
        $session = $request->session()->get('liveness.'.$attempt->id);
        abort_unless(! $attempt->practice_link_id && $session && ! $attempt->verified_at, 409);

        $student = DB::table('students')->find($attempt->student_id);
        $reference = Storage::disk('local')->get($student->reference);
        abort_unless($reference, 409, 'La foto de referencia no está disponible.');

        $result = $this->service('vision')->attach('reference', $reference, 'reference.jpg')
            ->post('/identity/verify', ['session_id' => $session])->throw()->json();
        abort_unless($result['verified'] ?? false, 422, 'No pudimos verificar tu identidad. Inténtalo de nuevo.');
        abort_unless(DB::table('attempts')->where('id', $attempt->id)
            ->whereNull('verified_at')
            ->update(['verified_at' => now()->timestamp, 'browser_binding' => hash('sha256', $binding = Str::random(64))]), 409);
        $request->session()->put('oral.'.$attempt->id, $binding);
        $request->session()->forget('liveness.'.$attempt->id);

        return response()->json(['verified' => true]);
    }

    private function current(stdClass $attempt): array
    {
        return DB::transaction(function () use ($attempt) {
            $attempt = DB::table('attempts')->lockForUpdate()->find($attempt->id);
            if ($attempt->suspended_at) {
                $tracker = app(ProctoringTracker::class);
                $summary = $tracker->summary($attempt);

                return [
                    'finished' => true,
                    'suspended' => true,
                    'suspensionReason' => $attempt->suspension_reason,
                    'strikes' => $summary['strikes'],
                    'maxStrikes' => $summary['maxStrikes'],
                ];
            }
            $questions = json_decode(DB::table('exams')->find($attempt->exam_id)->questions, true);
            $answers = DB::table('answers')->where('attempt_id', $attempt->id);
            (clone $answers)->whereNull('closed_at')->where('deadline', '<=', now()->timestamp)
                ->update(['closed_at' => DB::raw('deadline'), 'closed_by' => 'timeout']);
            $position = (clone $answers)->whereNotNull('closed_at')->count();

            if ($position >= count($questions)) {
                if (! $attempt->finished_at) {
                    DB::table('attempts')->where('id', $attempt->id)->update(['finished_at' => now()->timestamp]);
                }

                return ['finished' => true];
            }

            $answer = $answers->where('position', $position)->first();

            return [
                'finished' => false,
                'position' => $position,
                'total' => count($questions),
                'question' => $questions[$position],
                'deadline' => $answer?->deadline,
                'serverTime' => now()->timestamp,
            ];
        }, 3);
    }

    public function state(Request $request, string $token): JsonResponse
    {
        return response()->json($this->current($this->attempt($request, $token)));
    }

    public function voice(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        $state = $this->current($attempt);
        abort_if($state['finished'] || $state['deadline'], 409);

        $voice = app(OralSession::class)->open($attempt->exam_id);
        if (isset($voice['binding'])) {
            $request->session()->put('conversation.'.$attempt->id, ['binding' => $voice['binding'], 'issued' => now()->timestamp]);
        }

        return response()->json($voice)->header('Cache-Control', 'no-store');
    }

    public function start(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        $data = $request->validate([
            'position' => 'required|integer|min:0',
            'conversationId' => 'required|string|max:100|regex:/^[a-zA-Z0-9_-]+$/',
            'elapsed' => 'nullable|integer|min:0|max:3600',
        ]);
        $session = $request->session()->get('conversation.'.$attempt->id);
        abort_unless($session, 409);
        $state = DB::transaction(function () use ($attempt, $data, $session) {
            $state = $this->current($attempt);
            abort_if($state['finished'] || $data['position'] !== $state['position'], 409);
            $calls = DB::table('oral_calls');
            $call = $calls->where('binding', $session['binding'])->first();
            if (! $call) {
                abort_if($state['deadline'] || DB::table('oral_calls')->where('conversation_id', $data['conversationId'])->exists(), 409);
                $calls->insert(['attempt_id' => $attempt->id, 'binding' => $session['binding'], 'conversation_id' => $data['conversationId'],
                    'started_at' => max($session['issued'], now()->timestamp - ($data['elapsed'] ?? 0))]);
            } else {
                abort_unless((int) $call->attempt_id === $attempt->id && $call->conversation_id === $data['conversationId'], 409);
            }
            if (! $state['deadline']) {
                DB::table('answers')->insert(['attempt_id' => $attempt->id, 'position' => $state['position'],
                    'conversation_id' => $data['conversationId'], 'conversation_binding' => $session['binding'],
                    'started_at' => now()->timestamp, 'deadline' => now()->timestamp + 60]);
            }

            return $this->current($attempt);
        }, 3);

        return response()->json($state);
    }

    public function confirm(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        $data = $request->validate(['position' => 'required|integer|min:0', 'conversationId' => 'required|string|max:100']);

        return response()->json(DB::transaction(function () use ($attempt, $data) {
            $state = $this->current($attempt);
            // A delayed or repeated confirmation must never close a later question.
            if ($state['finished'] || $state['position'] > $data['position']) {
                return $state;
            }
            abort_unless($state['position'] === $data['position'] && $state['deadline'], 409);
            $updated = DB::table('answers')->where('attempt_id', $attempt->id)->where('position', $data['position'])
                ->where('conversation_id', $data['conversationId'])->whereNull('closed_at')->where('deadline', '>', now()->timestamp)
                ->update(['closed_at' => now()->timestamp, 'closed_by' => 'confirmed']);
            abort_unless($updated, 409);

            return $this->current($attempt);
        }, 3));
    }

    public function cameraOff(Request $request, string $token, ProctoringTracker $tracker): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        abort_if($attempt->finished_at || $attempt->suspended_at, 409);
        $summary = $tracker->record($attempt, 'camera_off');

        return response()->json(['warning' => 'camera_off', ...$summary]);
    }

    public function infraction(Request $request, string $token, ProctoringTracker $tracker): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        abort_if($attempt->finished_at || $attempt->suspended_at, 409);
        $kind = $request->validate([
            'kind' => 'required|string|in:tab_switch,window_blur',
        ])['kind'];

        $key = 'infraction.'.$attempt->id;
        $last = $request->session()->get($key, []);
        $recent = now()->timestamp - ($last['at'] ?? 0) <= 6;

        if ($recent) {
            return response()->json([
                'warning' => $last['kind'] ?? $kind,
                'recorded' => false,
                ...$tracker->summary($attempt),
            ]);
        }

        $summary = $tracker->record($attempt, $kind);
        $request->session()->put($key, ['kind' => $kind, 'at' => now()->timestamp]);

        return response()->json([
            'warning' => $kind,
            'recorded' => true,
            ...$summary,
        ]);
    }

    public function presence(Request $request, string $token, ProctoringTracker $tracker): JsonResponse
    {
        $attempt = $this->attempt($request, $token);
        abort_if($attempt->finished_at || $attempt->suspended_at, 409);
        $request->validate(['frame' => 'required|file|mimes:jpg,jpeg|max:500']);
        $result = $this->service('vision')->attach('frame', $request->file('frame')->get(), 'frame.jpg')
            ->post('/presence')->throw()->json();
        $people = (int) ($result['people'] ?? 0);
        $detections = is_array($result['detections'] ?? null) ? $result['detections'] : [];
        $prohibited = is_array($result['prohibited'] ?? null) ? $result['prohibited'] : [];
        $immediateProhibited = ['cell_phone', 'book', 'laptop'];
        $accessoryProhibited = ['cap', 'sunglasses', 'headphones'];
        $immediateKind = collect($prohibited)->first(fn ($item) => in_array($item, $immediateProhibited, true));
        $accessoryKind = collect($prohibited)->first(fn ($item) => in_array($item, $accessoryProhibited, true));
        $kind = match (true) {
            $people === 0 => 'out_of_frame',
            $people > 1 => 'multiple_people',
            default => null,
        };
        $key = 'presence.'.$attempt->id;
        $previous = $request->session()->get($key, []);
        $center = $result['center'] ?? null;
        $recent = now()->timestamp - ($previous['at'] ?? 0) <= 8;
        $tooFar = false;
        $personBox = collect($detections)->first(fn ($det) => ($det['kind'] ?? 'person') === 'person' && isset($det['box']) && count($det['box']) === 4);
        if ($people === 1 && $personBox) {
            [$x1, $y1, $x2, $y2] = $personBox['box'];
            $tooFar = ($y2 - $y1) < 0.22 && ($x2 - $x1) < 0.14;
        }
        // Compara el centro normalizado de la persona entre muestras consecutivas o si se alejó demasiado.
        $movement = ($recent && $center && ($previous['center'] ?? null)
            && hypot($center[0] - $previous['center'][0], $center[1] - $previous['center'][1]) > 0.25)
            || ($tooFar && ($previous['too_far'] ?? false) && $recent);
        $repeated = $kind && ($previous['kind'] ?? null) === $kind && $recent;
        $repeatedAccessory = $accessoryKind && ($previous['accessory'] ?? null) === $accessoryKind && $recent;
        $alert = $immediateKind ?: ($repeatedAccessory ? $accessoryKind : ($movement ? 'movement' : ($repeated ? $kind : null)));

        if ($alert && (! $recent || ($previous['logged'] ?? null) !== $alert)) {
            $summary = $tracker->record($attempt, $alert);
        } else {
            $summary = $tracker->summary($attempt);
        }
        $request->session()->put($key, [
            'kind' => $kind,
            'accessory' => $accessoryKind,
            'at' => now()->timestamp,
            'logged' => $alert,
            'center' => $center,
            'too_far' => $tooFar,
        ]);

        return response()->json([
            'warning' => $alert,
            'people' => $people,
            'prohibited' => $prohibited,
            'detections' => $detections,
            ...$summary,
        ]);
    }
}
