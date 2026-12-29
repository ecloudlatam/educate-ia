<?php

namespace App\Console\Commands;

use App\Access\Application\RegisterSuperuser;
use Illuminate\Console\Command;

final class CreateSuperuser extends Command
{
    protected $signature = 'educa:superuser {name} {email}';

    protected $description = 'Crear una cuenta de administración global';

    public function handle(RegisterSuperuser $register): int
    {
        try {
            $register->execute($this->argument('name'), $this->argument('email'), fn () => $this->secret('Contraseña del superusuario'));
        } catch (\DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Superusuario creado.');

        return self::SUCCESS;
    }
}
