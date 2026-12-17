<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('educa:superuser {name} {email}', function () {
    $email = Str::lower(trim($this->argument('email')));
    $name = trim($this->argument('name'));
    if (! $name || strlen($name) > 120 || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Ingresa un nombre y correo válidos.');

        return 1;
    }
    if (User::query()->where('email', $email)->exists()) {
        $this->error('Ya existe una cuenta con ese correo.');

        return 1;
    }
    $password = $this->secret('Contraseña del superusuario');
    if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
        $this->error('Ingresa una contraseña de entre 12 y 72 bytes.');

        return 1;
    }
    DB::transaction(function () use ($name, $email, $password) {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $email, 'password' => $password, 'role' => 'superuser',
        ])->save();
        $user->assignRole('superuser');
    });
    $this->info('Superusuario creado.');

    return 0;
})->purpose('Crear una cuenta de administración global');
