<?php

namespace App\Http\Integrations\Mineru;

use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

final class MineruConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    public ?int $tries = 3;

    public ?int $retryInterval = 1000;

    public ?bool $useExponentialBackoff = true;

    protected int $connectTimeout = 15;

    protected int $requestTimeout = 90;

    public function __construct(
        private ?string $apiKey = null,
        private string $baseUrl = 'https://mineru.net/api/v4',
    ) {}

    public function resolveBaseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    protected function defaultAuth(): TokenAuthenticator
    {
        $key = trim((string) ($this->apiKey ?? config('exam.mineru_key', '')));
        if ($key === '') {
            throw new \RuntimeException('Falta configurar MINERU_API_KEY en el portal');
        }

        return new TokenAuthenticator($key);
    }
}
