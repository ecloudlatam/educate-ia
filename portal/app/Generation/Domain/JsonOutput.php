<?php

namespace App\Generation\Domain;

final class JsonOutput
{
    public static function decode(string $textOutput): array
    {
        $decoded = json_decode($textOutput, true);
        if (! is_array($decoded)) {
            $cleaned = trim($textOutput);
            $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', $cleaned) ?? $cleaned;
            $decoded = json_decode($cleaned, true);
        }
        if (! is_array($decoded)) {
            $decoded = [];
        }

        return $decoded;
    }
}
