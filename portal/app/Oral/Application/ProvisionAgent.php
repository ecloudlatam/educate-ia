<?php

namespace App\Oral\Application;

final readonly class ProvisionAgent
{
    public function __construct(private Ports\AgentProvisioner $agents) {}

    /** @return array{id:string,created:bool,updated:bool} */
    public function execute(): array
    {
        $body = $this->agents->provision();
        $id = $body['agent_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            throw new \DomainException(is_string($body['detail'] ?? null) ? $body['detail'] : 'No se pudo crear el agente.');
        }

        return ['id' => $id, 'created' => ($body['created'] ?? false) === true, 'updated' => (bool) ($body['updated'] ?? false)];
    }
}
