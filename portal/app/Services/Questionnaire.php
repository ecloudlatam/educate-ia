<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class Questionnaire
{
    private function client()
    {
        if (! config('exam.llama_key')) {
            throw new \RuntimeException('LlamaCloud sin configurar');
        }

        return Http::baseUrl('https://api.cloud.llamaindex.ai/api')->withToken(config('exam.llama_key'))->acceptJson()->timeout(20);
    }

    public function upload(TemporaryUploadedFile $file): array
    {
        if ($file->getMimeType() === 'text/plain') {
            return [...$this->parse($file->get()), 'parse_job' => null];
        }
        $id = $this->client()->attach('file', $file->get(), $file->getClientOriginalName())->post('v1/beta/files', ['purpose' => 'parse'])->throw()->json('id');
        if (! $id) {
            throw new \RuntimeException;
        }
        $job = $this->client()->post('v2/parse', ['file_id' => $id, 'tier' => 'agentic', 'version' => 'latest'])->throw()->json('id');
        if (! $job) {
            throw new \RuntimeException;
        }

        return ['body' => '', 'parse_job' => $job];
    }

    public function result(string $job): ?array
    {
        $res = $this->client()->get('v2/parse/'.rawurlencode($job), ['expand' => 'markdown'])->throw();
        $status = $res->json('job.status');
        if (in_array($status, ['PENDING', 'RUNNING', 'QUEUED'])) {
            return null;
        }
        if ($status !== 'COMPLETED') {
            throw new \RuntimeException;
        }
        $pages = collect($res->json('markdown.pages'));
        if ($pages->contains(fn ($page) => isset($page['success']) && ! $page['success'])) {
            throw new \RuntimeException;
        }

        return $this->parse($pages->pluck('markdown')->implode("\n"));
    }

    public function parse(string $text): array
    {
        $questions = [];
        $answers = [];
        $knowledge = [];
        $lines = preg_split('/\R/u', $text);
        if ($lines === false) {
            throw new \RuntimeException('Documento inválido');
        }
        foreach ($lines as $line) {
            $line = trim($line, " *#\t");
            if ($line === '') {
                continue;
            }
            $answer = '';
            if (str_starts_with($line, '|')) {
                $cells = array_map('trim', explode('|', trim($line, '|')));
                $index = is_numeric(rtrim($cells[0], '.')) ? 1 : 0;
                $line = trim($cells[$index] ?? '', '* ');
                if (preg_match('/^(?:preguntas?|question|nro|n[º°]|#|[-: ]+)$/iu', $line)) {
                    continue;
                }
                $answer = $cells[$index + 1] ?? '';
            } elseif (preg_match('/^(?:respuesta(?: esperada| oficial)?|solución|answer|r)\s*\d*\**\s*[:.\-]\s*\**\s*(.*)$/iu', $line, $m)) {
                if ($answers) {
                    $answers[count($answers) - 1] = trim($m[1]);
                }

                continue;
            } else {
                $numbered = preg_match('/^(?:\d+[.)]\s*|(?:pregunta|question|p)\s*\d*\**\s*[:.\-]\s*|[-*]\s+)(.+)$/iu', $line, $m);
                if ($numbered) {
                    $line = $m[1];
                }
                $pair = preg_split('/\s+(?:respuesta(?: esperada)?|answer|solución)\s*:\s*/iu', $line, 2);
                $line = $pair[0];
                $answer = $pair[1] ?? '';
                if (! $numbered && ! str_ends_with($line, '?')) {
                    $knowledge[] = $line;

                    continue;
                }
            }
            $line = trim($line, " *\t");
            if ($line === '') {
                continue;
            }
            $questions[] = $line;
            $knowledge[] = $line;
            $answers[] = $answer !== '' ? $answer : '-';
        }

        return ['body' => implode("\n", $questions), 'expected' => implode("\n", $answers), 'document' => implode("\n", $knowledge)];
    }

    public static function checkExpected(string $body, ?string $expected): void
    {
        if (blank($expected)) {
            return;
        }
        $questions = preg_split('/\R/u', trim($body));
        $answers = preg_split('/\R/u', trim($expected));
        if (count($answers) !== count(array_filter($questions, fn ($q) => trim($q) !== '')) || in_array('', array_map('trim', $answers), true)) {
            throw ValidationException::withMessages(['mountedActionsData.0.expected' => 'Usa una línea por pregunta. Escribe un guion si falta una respuesta.']);
        }
    }

    public static function validate(string $text, string $key = 'questions'): array
    {
        $lines = collect(preg_split('/\R/u', $text))->map(fn ($line) => trim($line))->reject(fn ($line) => $line === '')->values();
        if ($lines->isEmpty() || $lines->count() > 30 || $lines->contains(fn ($line) => mb_strlen($line) > 500)) {
            throw ValidationException::withMessages([$key => 'Usa de 1 a 30 preguntas de hasta 500 caracteres, una por línea.']);
        }

        return $lines->all();
    }
}
