<?php

namespace App\Services;

use App\Oral\Application\OpenSession;

final readonly class OralSession
{
    public function __construct(private OpenSession $open) {}

    public function open(?int $id = null): array
    {
        return $this->open->prepareVoice($id) ?? abort(503, 'No se pudo preparar la llamada de ElevenLabs.');
    }
}
