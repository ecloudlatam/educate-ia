<?php

namespace App\Oral\Application;

use App\Oral\Application\Ports\OralStore;
use App\Oral\Application\Ports\VoiceGateway;
use App\Oral\Domain\Transcript;

final readonly class SyncResults
{
    public function __construct(private OralStore $store, private VoiceGateway $voice) {}

    public function execute(int $attempt): bool
    {
        if (! $this->voice->configured() || ! ($result = $this->store->results($attempt))) {
            return false;
        }
        foreach ($result['groups'] as $id => $answers) {
            if (! array_filter($answers, fn ($row) => $row->transcript === null)) {
                continue;
            }
            $data = $this->voice->transcript((string) $id, $answers[0]->conversation_binding);
            if ($data === null) {
                return false;
            }
            $transcript = new Transcript($data);
            $call = $result['calls'][$id] ?? null;
            if ($call && ! $transcript->matches($result['branch'])) {
                return false;
            }
            $texts = [];
            foreach ($answers as $answer) {
                $texts[$answer->id] = $transcript->text($answer, $call);
            }
            $this->store->save($attempt, $texts, $call && count($result['groups']) === 1 ? $transcript->suggestion() : null);
        }

        return true;
    }
}
