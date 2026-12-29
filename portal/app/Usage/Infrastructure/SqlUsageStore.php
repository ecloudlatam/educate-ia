<?php

namespace App\Usage\Infrastructure;

use App\Usage\Application\Ports\UsageStore;
use Illuminate\Support\Facades\DB;

final class SqlUsageStore implements UsageStore
{
    public function insert(array $entry): int
    {
        $entry['institution_id'] ??= auth()->user()?->institution_id;
        $entry['user_id'] ??= auth()->id();
        foreach (['request_payload', 'response_payload'] as $field) {
            $entry[$field] = $this->serializePayload($entry[$field]);
        }
        $entry['created_at'] = now();

        return (int) DB::table('api_consumptions')->insertGetId($entry);
    }

    private function serializePayload(mixed $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return null;
        }

        $text = is_string($payload)
            ? $payload
            : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '');

        if (mb_strlen($text) > 120000) {
            return mb_substr($text, 0, 120000)."\n… [truncado]";
        }

        return $text;
    }
}
