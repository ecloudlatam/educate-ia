<?php

namespace App\Oral\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Infrastructure\Http\CircuitOpen;
use App\Oral\Application\Ports\VisionGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final readonly class HttpVisionGateway implements VisionGateway
{
    public function __construct(private CircuitBreaker $breaker) {}

    private function send(string $circuit, \Closure $request): array
    {
        abort_unless(config('exam.internal_token'), 503, 'Falta configurar los servicios del examen.');
        try {
            $response = $this->breaker->execute($circuit, fn () => $request(Http::baseUrl(config('exam.vision_url'))
                ->withToken(config('exam.internal_token'))->acceptJson()->timeout(25)));
        } catch (ConnectionException|CircuitOpen) {
            abort(503, 'El servicio de visión no está disponible.');
        }

        return $response->throw()->json();
    }

    public function session(): array
    {
        return $this->send('vision-identity', fn ($client) => $client->post('/identity/session'));
    }

    public function verify(string $reference, string $session): array
    {
        return $this->send('vision-identity', fn ($client) => $client->attach('reference', $reference, 'reference.jpg')
            ->post('/identity/verify', ['session_id' => $session]));
    }

    public function presence(string $frame): array
    {
        return $this->send('vision-presence', fn ($client) => $client->attach('frame', $frame, 'frame.jpg')->post('/presence'));
    }
}
