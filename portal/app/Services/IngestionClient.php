<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class IngestionClient
{
    public function request(string $operation, array $data, ?TemporaryUploadedFile $file = null): ?array
    {
        $response = $this->send($operation, $data, $file);
        if (!array_key_exists('result', $response)) {
            throw new \RuntimeException('Respuesta de ingesta inválida');
        }
        if ($usage = $response['usage'] ?? null) {
            if (($usage['provider'] ?? null) === 'llamaparse' && isset($usage['response_payload']['pages_ok'])) {
                $usage['credits_used'] = $usage['response_payload']['pages_ok']
                    * ApiUsageLogger::llamaCreditsPerPage($usage['model']);
            }
            app(ApiUsageLogger::class)->record($usage);
        }

        return $response['result'];
    }

    protected function send(string $operation, array $data, ?TemporaryUploadedFile $file): array
    {
        $token = config('exam.ingestion_token');
        if (!$token) {
            throw new \RuntimeException('Falta configurar INGESTION_TOKEN');
        }
        $client = Http::baseUrl(config('exam.ingestion_url'))->acceptJson()->withToken($token)
            ->withoutRedirecting()->connectTimeout(5)->timeout(300);
        if (!$file) {
            return $client->post($operation, $data)->throw()->json();
        }

        $stream = $file->readStream();
        try {
            return $client->attach('file', $stream, $file->getClientOriginalName())
                ->post($operation, ['options' => json_encode($data, JSON_THROW_ON_ERROR)])->throw()->json();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
