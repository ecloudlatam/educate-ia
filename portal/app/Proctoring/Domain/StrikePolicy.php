<?php

namespace App\Proctoring\Domain;

final readonly class StrikePolicy
{
    public function __construct(public int $limit)
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Se requiere al menos una infracción.');
        }
    }

    public function decide(int $count, bool $alreadySuspended, ?string $reason, ?string $kind = null): array
    {
        $suspended = $alreadySuspended || $count >= $this->limit;

        return [
            'strikes' => $count,
            'maxStrikes' => $this->limit,
            'suspended' => $suspended,
            'suspensionReason' => $suspended && ! $alreadySuspended ? ($kind ?? $reason) : $reason,
        ];
    }
}
