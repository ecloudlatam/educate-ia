<?php

namespace App\Oral\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Infrastructure\Http\CircuitOpen;
use App\Oral\Application\Ports\AgentProvisioner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class HttpAgentProvisioner implements AgentProvisioner
{
    public function provision(): array
    {
        $token = config('exam.internal_token');
        if (! $token) {
            throw new \DomainException('Configura INTERNAL_API_TOKEN en el portal y en agents.');
        }
        try {
            $response = $this->breaker->execute('agent-publish', fn () => Http::baseUrl(config('exam.agents_url'))->withToken($token)->acceptJson()->timeout(25)->post('/provision'));
        } catch (ConnectionException|CircuitOpen $error) {
            throw new \DomainException('No se pudo contactar con agents. Revisa AGENTS_URL y el estado del servicio.', 0, $error);
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new \DomainException(is_string($body['detail'] ?? null) ? $body['detail'] : 'No se pudo crear el agente.');
        }

        return $body;
    }

    public function __construct(private CircuitBreaker $breaker) {}

}
