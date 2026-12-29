<?php

namespace App\Http\Controllers;

use App\Http\Requests\Practice\EnterPracticeRequest;
use App\Practice\Application\EnterPractice;
use App\Practice\Application\EntryDenied;
use App\Practice\Application\ShowPractice;

class PracticeController extends Controller
{
    public function show(string $token, ShowPractice $show)
    {

        return response()->view('practice', $show->execute($token))->header('Cache-Control', 'no-store');
    }

    public function enter(EnterPracticeRequest $request, string $token, EnterPractice $enter)
    {
        $id = $request->validated()['cedula'];
        $result = $enter->execute($token, $id);
        if ($result instanceof EntryDenied) {
            $message = match ($result) {
                EntryDenied::Suspended => 'Tu acceso a esta evaluación con este enlace fue suspendido automáticamente por infracciones de supervisión.',
                EntryDenied::OutsideGroup => 'Tu número de identificación no está habilitado en el grupo de estudiantes asignado a esta evaluación.',
                EntryDenied::InvalidIdentity => 'No se pudo confirmar la cédula. Revisa los diez dígitos.',
                EntryDenied::Unavailable => 'No pudimos consultar la cédula. Inténtalo más tarde.',
            };

            return back()->withInput()->withErrors(['cedula' => $message]);
        }
        $request->session()->put('oral.'.$result->attemptId, $result->binding);

        return redirect()->route('oral.show', $result->token);
    }
}
