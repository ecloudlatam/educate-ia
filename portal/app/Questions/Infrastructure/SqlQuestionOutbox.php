<?php

namespace App\Questions\Infrastructure;

use App\Questions\Application\GenerationRequest;
use App\Questions\Application\Ports\QuestionOutbox;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SqlQuestionOutbox implements QuestionOutbox
{
    public function enabled(): bool
    {
        return filled(config('exam.question_bus_url'));
    }

    public function stage(GenerationRequest $request): void
    {
        // Only the portal reads this snapshot. No PHP objects cross the bus.
        DB::table('question_outbox')->insert([
            'id' => (string) Str::uuid(),
            'generation_id' => $request->config['generation_id'],
            'snapshot' => Crypt::encrypt($request),
            'created_at' => now(),
        ]);
    }
}
