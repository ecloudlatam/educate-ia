<?php

namespace App\Oral\Application\Ports;

interface AgentProvisioner
{
    public function provision(): array;
}
