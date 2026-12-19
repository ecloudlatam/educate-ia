<?php

namespace App\Http\Controllers;

use App\Services\PracticeLink;
use App\Services\ProctoringTracker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PracticeController extends Controller
{
    public function show(string $token)
    {
        $link = PracticeLink::active($token);

        return response()->view('practice', ['exam' => DB::table('exams')->find($link->exam_id, ['title']), 'link' => $link, 'token' => $token])->header('Cache-Control', 'no-store');
    }

    public function enter(Request $request, string $token, ProctoringTracker $tracker)
    {
        $link = PracticeLink::active($token);
        $id = $request->validate(['cedula' => ['required', 'string', 'regex:/^[0-9]{10}$/D'], 'consent' => 'accepted'])['cedula'];
        if ($tracker->isSuspendedForLink($link->id, $id)) {
            return back()->withInput()->withErrors([
                'cedula' => 'Tu acceso a esta evaluación con este enlace fue suspendido automáticamente por infracciones de supervisión.',
            ]);
        }
        if (! empty($link->student_group_id)) {
            $isAllowed = DB::table('student_group_members')
                ->where('student_group_id', (int) $link->student_group_id)
                ->where('identification', $id)
                ->exists();
            if (! $isAllowed) {
                return back()->withInput()->withErrors([
                    'cedula' => 'Tu número de identificación no está habilitado en el grupo de estudiantes asignado a esta evaluación.',
                ]);
            }
        }
        $error = 'No pudimos consultar la cédula. Inténtalo más tarde.';
        if (! config('exam.ecuador_key')) {
            return back()->withInput()->withErrors(['cedula' => $error]);
        }
        try {
            $response = Http::acceptJson()->withToken(config('exam.ecuador_key'))->timeout(10)
                ->get("https://api.ecuadorapi.com/api/v1/cedulas/$id/nombres");
        } catch (ConnectionException) {
            return back()->withInput()->withErrors(['cedula' => $error]);
        }
        $name = $response->json('data.full_name');
        if (! $response->successful() || $response->json('data.id') !== $id || ! is_string($name) || blank($name) || mb_strlen($name) > 255) {
            return back()->withInput()->withErrors(['cedula' => $response->serverError() || in_array($response->status(), [401, 403, 429]) ? $error : 'No se pudo confirmar la cédula. Revisa los diez dígitos.']);
        }
        PracticeLink::active($token);
        $private = Str::random(64);
        $binding = Str::random(64);
        $attemptId = DB::table('attempts')->insertGetId([
            'exam_id' => $link->exam_id,
            'practice_link_id' => $link->id,
            'participant' => trim($name),
            'participant_id' => $id,
            'token_hash' => hash('sha256', $private),
            'browser_binding' => hash('sha256', $binding),
            'created_at' => now()->timestamp,
            'expires_at' => now()->addHours(2)->timestamp,
        ]);
        $tracker->registerEntry(DB::table('attempts')->find($attemptId), $link);
        $request->session()->put('oral.'.$attemptId, $binding);

        return redirect()->route('oral.show', $private);
    }
}
