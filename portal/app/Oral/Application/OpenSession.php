<?php

namespace App\Oral\Application;

use App\Oral\Application\Ports\OralStore;
use App\Oral\Application\Ports\VoiceGateway;

final readonly class OpenSession
{
    public function __construct(private OralStore $store, private VoiceGateway $voice) {}

    public function prepareVoice(?int $id = null): ?array
    {
        $response = $this->execute($id);
        if (! empty($response['pending'])) {
            return ['pending' => true];
        }
        $url = $response['signed_url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        return ['signed_url' => $url, 'binding' => bin2hex(random_bytes(24))];
    }

    public function execute(?int $id): array
    {
        if (! $this->voice->configured()) {
            return [];
        }
        if (! $id) {
            return $this->voice->session([]);
        }
        if ($branch = $this->store->branch($id)) {
            return $this->voice->session(['branch_id' => $branch]);
        }

        return $this->store->prepare($id, function (object $exam, string $key) use ($id) {
            $payload = $exam->branch_id ? ['branch_id' => $exam->branch_id] : ['exam' => [
                'key' => $key, 'scenario' => '', 'syllabus' => $exam->syllabus, 'rubric' => $exam->rubric,
                'questions' => json_decode($exam->questions, true),
                'expected' => trim((string) $exam->expected) !== '' ? preg_split('/\R/u', trim($exam->expected)) : [],
                'document' => $exam->document ?: $exam->syllabus, 'knowledge_id' => $exam->knowledge_id,
            ]];
            $response = $this->voice->session($payload);
            if (! empty($response['knowledge_id'])) {
                $this->store->remember($id, $response['knowledge_id'], $response['branch_id'] ?? null);
            }

            return $response;
        });
    }
}
