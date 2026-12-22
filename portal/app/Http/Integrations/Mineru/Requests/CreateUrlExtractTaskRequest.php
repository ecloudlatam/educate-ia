<?php

namespace App\Http\Integrations\Mineru\Requests;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

final class CreateUrlExtractTaskRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        private string $url,
        private string $modelVersion = 'vlm',
        private string $language = 'latin',
        private string $dataId = '',
        private ?string $pageRanges = null,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/extract/task';
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultBody(): array
    {
        $body = [
            'url' => $this->url,
            'is_ocr' => false,
            'enable_formula' => true,
            'enable_table' => true,
            'language' => $this->language,
            'model_version' => $this->modelVersion,
            'data_id' => $this->dataId !== '' ? $this->dataId : 'doc-'.bin2hex(random_bytes(8)),
        ];
        if ($this->pageRanges !== null && $this->pageRanges !== '') {
            $body['page_ranges'] = $this->pageRanges;
        }

        return $body;
    }
}
