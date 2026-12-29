<?php

namespace App\Study\Domain;

final class PlanRevision
{
    public static function resolve(object $plan, array $response, ?int $resolvedPageStart, ?int $resolvedPageEnd,
        array $resolvedSectionIds, int $turnTokens): array
    {
        $planUpdated = (bool) ($response['plan_updated'] ?? false);
        $newPlanJson = $response['plan_json'] ?? null;
        $documentUpdated = (bool) ($response['document_updated'] ?? false);
        $generatedDocument = is_array($response['generated_document'] ?? null) ? $response['generated_document'] : null;

        $updates = [
            'stage' => (string) ($response['stage'] ?? $plan->stage),
            'page_start' => $resolvedPageStart,
            'page_end' => $resolvedPageEnd,
            'section_ids' => $resolvedSectionIds ?: null,
            'scope_summary' => (string) ($response['scope_summary'] ?? $plan->scope_summary ?? ''),
            'total_tokens' => (int) $plan->total_tokens + $turnTokens,
        ];

        if ($planUpdated && is_array($newPlanJson)) {
            $updates['plan_json'] = $newPlanJson;
            $updates['version'] = (int) $plan->version + 1;
        }

        $meta = [
            'stage' => $updates['stage'],
            'intent' => $response['intent'] ?? null,
            'plan_updated' => $planUpdated,
            'document_updated' => $documentUpdated,
            'version' => $updates['version'] ?? $plan->version,
            'langsmith_run_id' => $response['langsmith_run_id'] ?? null,
            'tokens' => $turnTokens,
        ];
        if ($documentUpdated && $generatedDocument !== null) {
            $meta['document'] = $generatedDocument;
        }

        return [$updates, $meta];
    }
}
