<?php

namespace App\Http\Integrations\Mineru\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

final class CreateBatchUploadRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        private string $filename,
        private string $modelVersion = 'vlm',
        private string $language = 'latin',
        private string $dataId = '',
    ) {}

    public function resolveEndpoint(): string
    {
        return '/file-urls/batch';
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultBody(): array
    {
        return [
            'enable_formula' => true,
            'enable_table' => true,
            'language' => $this->language,
            'model_version' => $this->modelVersion,
            'files' => [[
                'name' => $this->filename,
                'data_id' => $this->dataId !== '' ? $this->dataId : 'doc-'.bin2hex(random_bytes(8)),
            ]],
        ];
    }
}
