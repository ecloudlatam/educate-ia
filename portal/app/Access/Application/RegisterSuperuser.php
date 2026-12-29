<?php

namespace App\Access\Application;

final readonly class RegisterSuperuser
{
    public function __construct(private Ports\SuperuserAccounts $accounts) {}

    public function execute(string $name, string $email, \Closure $askPassword): void
    {
        $name = trim($name);
        $email = mb_strtolower(trim($email));
        if (! $name || strlen($name) > 120 || strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Ingresa un nombre y correo válidos.');
        }
        if ($this->accounts->exists($email)) {
            throw new \DomainException('Ya existe una cuenta con ese correo.');
        }
        $password = $askPassword();
        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
            throw new \DomainException('Ingresa una contraseña de entre 12 y 72 bytes.');
        }
        $this->accounts->create($name, $email, $password);
    }
}
