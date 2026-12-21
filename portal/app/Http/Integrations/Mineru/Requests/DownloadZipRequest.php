<?php

namespace App\Http\Integrations\Mineru\Requests;

use Saloon\Enums\Method;
use Saloon\Http\SoloRequest;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

final class DownloadZipRequest extends SoloRequest
{
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected Method $method = Method::GET;

    protected int $requestTimeout = 180;

    public function __construct(private string $zipUrl) {}

    public function resolveEndpoint(): string
    {
        return $this->zipUrl;
    }
}
