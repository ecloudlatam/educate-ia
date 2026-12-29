<?php

namespace App\Usage\Application\Ports;

interface UsageRecorder
{
    /**
     * @param  array{
     *     institution_id?: int|null,
     *     group_id?: int|null,
     *     user_id?: int|null,
     *     material_id?: int|null,
     *     provider: string,
     *     model?: string|null,
     *     extracted_type: string,
     *     request_payload?: mixed,
     *     response_payload?: mixed,
     *     prompt_tokens?: int,
     *     completion_tokens?: int,
     *     total_tokens?: int,
     *     credits_used?: int,
     *     estimated_cost_usd?: float|null,
     *     duration_ms?: int,
     *     status?: string
     * }  $entry
     */
    public function record(array $entry): int;
}
