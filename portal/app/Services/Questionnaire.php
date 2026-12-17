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
            return ['body' => $this->extract($file->get()), 'parse_job' => null];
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

    public function result(string $job): ?string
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

        return $this->extract($pages->pluck('markdown')->implode("\n"));
    }

    public function extract(string $text): string
    {
        $questions = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line, " *#\t");
            if (str_starts_with($line, '|')) {
                $cells = array_map('trim', explode('|', trim($line, '|')));
                $line = $cells[is_numeric(rtrim($cells[0], '.')) ? 1 : 0] ?? '';
                if (preg_match('/^(preguntas?|question|[-: ]+)$/iu', $line)) {
                    continue;
                }
            } elseif (! preg_match('/^(?:\d+[.)]\s*|(?:pregunta|question|p)\s*\d*\s*[:.\-]\s*|[-*]\s+)(.+)$/iu', $line, $m)) {
                if (! str_ends_with($line, '?')) {
                    continue;
                }
            } else {
                $line = $m[1];
            }
            $line = trim($line, " *\t");
            if ($line !== '') {
                $questions[] = $line;
            }
        }

        return implode("\n", $questions);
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
