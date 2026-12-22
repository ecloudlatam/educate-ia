<?php

use App\Models\User;
use App\Services\OralResults;
use App\Services\Questionnaire;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Resend\Client;
use Resend\Exceptions\ErrorException;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('educa:superuser {name} {email}', function () {
    $email = Str::lower(trim($this->argument('email')));
    $name = trim($this->argument('name'));
    if (! $name || strlen($name) > 120 || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Ingresa un nombre y correo válidos.');

        return 1;
    }
    if (User::query()->where('email', $email)->exists()) {
        $this->error('Ya existe una cuenta con ese correo.');

        return 1;
    }
    $password = $this->secret('Contraseña del superusuario');
    if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
        $this->error('Ingresa una contraseña de entre 12 y 72 bytes.');

        return 1;
    }
    DB::transaction(function () use ($name, $email, $password) {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $email, 'password' => $password, 'role' => 'superuser',
        ])->save();
        $user->assignRole('superuser');
    });
    $this->info('Superusuario creado.');

    return 0;
})->purpose('Crear una cuenta de administración global');

Artisan::command('educa:agent:publish', function () {
    $token = config('exam.internal_token');
    if (! $token) {
        $this->error('Configura INTERNAL_API_TOKEN en el portal y en agents.');

        return 1;
    }

    try {
        $response = Http::baseUrl(config('exam.agents_url'))
            ->withToken($token)->acceptJson()->timeout(25)->post('/provision');
    } catch (ConnectionException) {
        $this->error('No se pudo contactar con agents. Revisa AGENTS_URL y el estado del servicio.');

        return 1;
    }

    $agentId = $response->json('agent_id');
    if (! $response->successful() || ! is_string($agentId) || ! preg_match('/^[A-Za-z0-9_-]+$/', $agentId)) {
        $detail = $response->json('detail');
        $this->error(is_string($detail) ? $detail : 'No se pudo crear el agente.');

        return 1;
    }

    if ($response->json('created') === true) {
        $this->info('Agente creado en ElevenLabs.');
        $this->line('Guarda este valor en las variables del servicio agents para activarlo:');
    } elseif ($response->json('updated')) {
        $this->info('Agente actualizado en ElevenLabs.');
    } else {
        $this->info('El servicio agents ya tiene un agente configurado.');
    }
    $this->line('ELEVENLABS_AGENT_ID='.$agentId);

    return 0;
})->purpose('Crear o actualizar el agente privado para la evaluación oral en ElevenLabs');

Artisan::command('educa:mail:test {recipient=delivered@resend.dev}', function () {
    $recipient = trim($this->argument('recipient'));
    if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $this->error('Ingresa un correo válido.');

        return 1;
    }

    $sender = config('services.resend.from');
    if (! filled(config('services.resend.key')) || ! filled($sender)) {
        $this->error('Configura RESEND_API_KEY y RESEND_FROM.');

        return 1;
    }

    try {
        $email = app(Client::class)->emails->send([
            'from' => $sender,
            'to' => [$recipient],
            'subject' => 'Educa IA - Prueba de correo',
            'text' => 'Mensaje de diagnóstico de la configuración de correo de Educa IA.',
        ]);
    } catch (ErrorException $exception) {
        $this->error($exception->getErrorType().' - '.$exception->getErrorMessage());

        return 1;
    } catch (Exception $exception) {
        $this->error('Falló la conexión con Resend ('.class_basename($exception).').');

        return 1;
    }

    $this->info('Resend aceptó el correo. ID: '.$email->id);

    return 0;
})->purpose('Probar el correo de Educa IA y mostrar la respuesta de Resend');

Artisan::command('educa:results', function () {
    $pending = DB::table('attempts')->whereNotNull('finished_at')
        ->where('finished_at', '>=', now()->subDay()->timestamp)
        ->whereExists(fn ($q) => $q->selectRaw('1')->from('answers')->whereColumn('answers.attempt_id', 'attempts.id')->whereNull('transcript'))
        ->orderByDesc('finished_at')->pluck('id');
    foreach ($pending as $id) {
        try {
            app(OralResults::class)->sync($id);
        } catch (Throwable $error) {
            logger()->warning('Error al importar evaluación oral', ['attempt' => $id, 'type' => $error::class]);
        }
    }
})->purpose('Importar transcripciones y sugerencias de las llamadas finalizadas');

Schedule::command('educa:results')->everyMinute()->withoutOverlapping(10);

Artisan::command('educa:documents', function () {
    $pending = DB::table('materials')
        ->where('kind', 'questions')
        ->whereNotNull('parse_job')
        ->where('parse_job', '!=', \App\Services\DocumentIngestion::QUEUED_UPLOAD_STATE)
        ->orderBy('id')
        ->get();

    foreach ($pending as $material) {
        try {
            $result = app(Questionnaire::class)->result((string) $material->parse_job, $material);
            if ($result !== null) {
                DB::table('materials')
                    ->where('id', $material->id)
                    ->where('parse_job', $material->parse_job)
                    ->update([...$result, 'parse_job' => null, 'updated_at' => now()]);
            }
        } catch (Throwable $error) {
            logger()->warning('Error al procesar documento en MinerU', ['material' => $material->id, 'type' => $error::class, 'message' => $error->getMessage()]);
            if (str_contains($error->getMessage(), 'MinerU finalizó con estado')) {
                $opts = json_decode((string) $material->parse_options, true) ?: [];
                unset($opts['pending_path']);
                $opts['upload_error'] = mb_substr($error->getMessage(), 0, 240);
                DB::table('materials')
                    ->where('id', $material->id)
                    ->where('parse_job', $material->parse_job)
                    ->update(['parse_job' => null, 'parse_options' => json_encode($opts, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }
        }
    }
})->purpose('Completar extracciones pendientes de libros e imágenes en MinerU');

Schedule::command('educa:documents')->everyMinute()->withoutOverlapping(10);
