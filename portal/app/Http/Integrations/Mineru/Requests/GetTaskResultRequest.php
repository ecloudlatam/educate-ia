<?php

namespace App\Http\Integrations\Mineru\Requests;

use Saloon\Enums\Method;
use Saloon\Http\Request;

final class GetTaskResultRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(private string $taskId) {}

    public function resolveEndpoint(): string
    {
        return '/extract/task/'.rawurlencode($this->taskId);
    }
}
