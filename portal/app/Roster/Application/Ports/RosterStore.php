<?php

namespace App\Roster\Application\Ports;

interface RosterStore
{
    /** @return array{inserted:int,updated:int,total:int} */
    public function sync(int $groupId, array $entries): array;
}
