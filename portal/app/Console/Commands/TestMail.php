<?php

namespace App\Console\Commands;

use App\Invitations\Application\SendTestMail;
use Illuminate\Console\Command;

final class TestMail extends Command
{
    protected $signature = 'educa:mail:test {recipient=delivered@resend.dev}';

    protected $description = 'Probar el correo de Educa IA y mostrar la respuesta de Resend';

    public function handle(SendTestMail $test): int
    {
        try {
            $id = $test->execute($this->argument('recipient'));
        } catch (\DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Resend aceptó el correo. ID: '.$id);

        return self::SUCCESS;
    }
}
