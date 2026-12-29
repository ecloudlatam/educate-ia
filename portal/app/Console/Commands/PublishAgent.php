<?php

namespace App\Console\Commands;

use App\Oral\Application\ProvisionAgent;
use Illuminate\Console\Command;

final class PublishAgent extends Command
{
    protected $signature = 'educa:agent:publish';

    protected $description = 'Crear o actualizar el agente privado para la evaluación oral en ElevenLabs';

    public function handle(ProvisionAgent $publish): int
    {
        try {
            $result = $publish->execute();
        } catch (\DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        if ($result['created'] === true) {
            $this->info('Agente creado en ElevenLabs.');
            $this->line('Guarda este valor en las variables del servicio agents para activarlo:');
        } elseif ($result['updated']) {
            $this->info('Agente actualizado en ElevenLabs.');
        } else {
            $this->info('El servicio agents ya tiene un agente configurado.');
        }
        $this->line('ELEVENLABS_AGENT_ID='.$result['id']);

        return self::SUCCESS;
    }
}
