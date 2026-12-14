#!/usr/bin/env php
<?php

declare(strict_types=1);

// Uso: php bin/create_admin.php "Nombre Completo" correo@dominio.com
// La contraseña se pide por STDIN para no dejarla en el historial de shell.

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once __DIR__ . '/console_input.php';

use App\Models\Usuario;

if ($argc < 3) {
    fwrite(STDERR, "Uso: php bin/create_admin.php \"Nombre\" correo@dominio.com\n");
    exit(1);
}

[$_, $nombre, $email] = $argv;

$password = aulasender_leer_contrasena("Contraseña para {$email}: ");

if (strlen($password) < 10) {
    fwrite(STDERR, "La contraseña debe tener al menos 10 caracteres.\n");
    exit(1);
}

if (Usuario::buscarPorEmail($email)) {
    fwrite(STDERR, "Ya existe un usuario activo con ese correo.\n");
    exit(1);
}

$id = Usuario::crear($nombre, $email, $password, 'administrador');
fwrite(STDOUT, "Administrador creado con id {$id}.\n");
