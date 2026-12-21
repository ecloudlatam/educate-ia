<?php

namespace App\Services\Mineru;

use Saloon\Enums\Method;
use Saloon\Http\Request;

final class GetBatchResultRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private string $batchId) {}

    public function resolveEndpoint(): string
    {
        return '/extract-results/batch/'.rawurlencode($this->batchId);
    }
}
