<?php

namespace App\Http\Integrations\Mineru\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\SoloRequest;
use Saloon\Traits\Body\HasStreamBody;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;

final class UploadPresignedFileRequest extends SoloRequest implements HasBody
{
    use AlwaysThrowOnErrors;
    use HasStreamBody;
    use HasTimeout;

    protected Method $method = Method::PUT;

    protected int $requestTimeout = 300;

    /**
     * @param  resource|string  $payload
     */
    public function __construct(
        private string $uploadUrl,
        private mixed $payload,
    ) {}

    public function resolveEndpoint(): string
    {
        return $this->uploadUrl;
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        // Prevent Guzzle from auto-guessing Content-Type (e.g. application/octet-stream for Livewire .bin temp files),
        // which breaks Aliyun OSS pre-signed URL signatures signed with an empty Content-Type.
        return ['Content-Type' => ''];
    }

    protected function defaultBody(): mixed
    {
        if (is_resource($this->payload)) {
            return $this->payload;
        }
        $stream = fopen('php://temp', 'rb+');
        fwrite($stream, (string) $this->payload);
        rewind($stream);

        return $stream;
    }
}
