<?php

namespace App\Http\Controllers;

use App\Services\PracticeLink;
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

    public function enter(Request $request, string $token)
    {
        $link = PracticeLink::active($token);
        $id = $request->validate(['cedula' => ['required', 'string', 'regex:/^[0-9]{10}$/D'], 'consent' => 'accepted'])['cedula'];
        $error = 'No pudimos consultar la cédula. Inténtalo más tarde.';
        if (! config('exam.ecuador_key')) {
            return back()->withErrors(['cedula' => $error]);
        }
        try {
            $response = Http::acceptJson()->withToken(config('exam.ecuador_key'))->timeout(10)
                ->get("https://api.ecuadorapi.com/api/v1/cedulas/$id/nombres");
        } catch (ConnectionException) {
            return back()->withErrors(['cedula' => $error]);
        }
        $name = $response->json('data.full_name');
        if (! $response->successful() || $response->json('data.id') !== $id || ! is_string($name) || blank($name) || mb_strlen($name) > 255) {
            return back()->withErrors(['cedula' => $response->serverError() || in_array($response->status(), [401, 403, 429]) ? $error : 'No se pudo confirmar la cédula. Revisa los diez dígitos.']);
        }
        PracticeLink::active($token);
        $private = Str::random(64);
        $binding = Str::random(64);
        $attempt = DB::table('attempts')->insertGetId(['exam_id' => $link->exam_id, 'practice_link_id' => $link->id,
            'participant' => trim($name), 'token_hash' => hash('sha256', $private), 'browser_binding' => hash('sha256', $binding),
            'expires_at' => now()->addHours(2)->timestamp]);
        $request->session()->put('oral.'.$attempt, $binding);

        return redirect()->route('oral.show', $private);
    }
}
