<?php

namespace App\Oral\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Infrastructure\Http\CircuitOpen;
use App\Oral\Application\Ports\VoiceGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final readonly class AgentVoiceGateway implements VoiceGateway
{
    public function __construct(private CircuitBreaker $breaker) {}

    public function configured(): bool
    {
        return (bool) config('exam.internal_token');
    }

    public function session(array $payload): array
    {
        try {
            $response = $this->breaker->execute('oral-session', fn () => Http::baseUrl(config('exam.agents_url'))
                ->acceptJson()->withToken(config('exam.internal_token'))->timeout(45)->post('/session', $payload ?: null));
        } catch (ConnectionException|CircuitOpen) {
            return [];
        }

        return $response->successful() && is_array($response->json()) ? $response->json() : [];
    }

    public function transcript(string $id, ?string $binding): ?array
    {
        try {
            $response = $this->breaker->execute('oral-transcript', fn () => Http::baseUrl(config('exam.agents_url'))
                ->withToken(config('exam.internal_token'))->timeout(20)
                ->get('/transcript/'.rawurlencode($id), ['binding' => $binding]));
        } catch (ConnectionException|CircuitOpen) {
            return null;
        }

        return $response->successful() && is_string($response->json('text')) ? $response->json() : null;
    }
}
