<?php

namespace App\Study\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Study\Application\Ports\PlanningAgent;
use Illuminate\Support\Facades\Http;

final readonly class LangGraphPlanner implements PlanningAgent
{
    public function __construct(private CircuitBreaker $breaker) {}

    public function overview(array $payload): array
    {
        return $this->postToAgents('/graph/study-plan/overview', $payload);
    }

    public function turn(array $payload): array
    {
        return $this->postToAgents('/graph/study-plan/turn', $payload);
    }

    private function postToAgents(string $path, array $payload): array
    {
        $baseUrl = rtrim((string) config('exam.agents_url'), '/');
        $token = (string) config('exam.internal_token');

        if ($baseUrl === '' || $token === '') {
            throw new \RuntimeException('Configura AGENTS_URL e INTERNAL_API_TOKEN para usar el agente de planes de estudio.');
        }

        $payload['model_name'] = config('exam.gemini_model');
        $response = $this->breaker->execute('study-plan', fn () => Http::baseUrl($baseUrl)
            ->withToken($token)
            ->acceptJson()
            ->timeout(90)
            ->post($path, $payload));

        if (! $response->successful()) {
            $detail = $response->json('detail');
            throw new \RuntimeException(
                is_string($detail) && $detail !== ''
                    ? $detail
                    : 'El servicio de agentes devolvió un error (HTTP '.$response->status().').'
            );
        }

        return $response->json() ?? [];
    }
}
