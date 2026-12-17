<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class OralSession
{
    public function open(?int $id = null): array
    {
        abort_unless(config('exam.internal_token'), 503);
        if (! $id) {
            return $this->request([]);
        }
        $branch = DB::table('exams')->where('id', $id)->value('branch_id');
        if ($branch) {
            return $this->request(['branch_id' => $branch]);
        }

        return Cache::lock('voice-setup-'.$id, 60)->block(35, function () use ($id) {
            $exam = DB::table('exams')->find($id);
            $payload = $exam->branch_id ? ['branch_id' => $exam->branch_id] : ['exam' => [
                'key' => substr(hash_hmac('sha256', "exam:{$exam->institution_id}:{$id}", config('app.key')), 0, 32),
                'scenario' => $exam->scenario, 'syllabus' => $exam->syllabus, 'rubric' => $exam->rubric,
                'questions' => json_decode($exam->questions, true),
                'expected' => filled($exam->expected) ? preg_split('/\R/u', trim($exam->expected)) : [],
                'document' => $exam->document ?: $exam->syllabus, 'knowledge_id' => $exam->knowledge_id,
            ]];

            return $this->request($payload, $id);
        });
    }

    private function request(array $payload, ?int $id = null): array
    {
        $error = 'No se pudo preparar la llamada de ElevenLabs.';
        try {
            $response = Http::baseUrl(config('exam.agents_url'))->acceptJson()->withToken(config('exam.internal_token'))->timeout(45)->post('/session', $payload ?: null);
        } catch (ConnectionException) {
            abort(503, $error);
        }
        abort_unless($response->successful(), 503, $error);
        if ($id && $response->json('knowledge_id')) {
            DB::table('exams')->where('id', $id)->update(['knowledge_id' => $response->json('knowledge_id'), 'branch_id' => $response->json('branch_id')]);
        }
        if ($response->json('pending')) {
            return ['pending' => true];
        }
        abort_unless(filled($response->json('signed_url')), 503, $error);

        return ['signed_url' => $response->json('signed_url'), 'binding' => Str::random(48)];
    }
}
