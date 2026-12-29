<?php

namespace App\Practice\Infrastructure;

use App\Infrastructure\Http\CircuitBreaker;
use App\Infrastructure\Http\CircuitOpen;
use App\Practice\Application\IdentityLookup;
use App\Practice\Application\IdentityUnavailable;
use App\Practice\Domain\Identity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class EcuadorIdentityLookup implements IdentityLookup
{
    public function __construct(private CircuitBreaker $breaker) {}

    public function find(string $number): ?Identity
    {
        $key = config('exam.ecuador_key');
        if (! $key) {
            throw new IdentityUnavailable;
        }
        try {
            $response = $this->breaker->execute('ecuador', fn () => Http::acceptJson()->withToken($key)->timeout(10)
                ->get("https://api.ecuadorapi.com/api/v1/cedulas/$number/nombres"));
        } catch (ConnectionException|CircuitOpen) {
            throw new IdentityUnavailable;
        }
        if ($response->serverError() || in_array($response->status(), [401, 403, 408, 429], true)) {
            throw new IdentityUnavailable;
        }
        $name = $response->json('data.full_name');
        $id = $response->json('data.id');

        return $response->successful() && is_string($name) && is_string($id) ? new Identity($id, $name) : null;
    }
}
