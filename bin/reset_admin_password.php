#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once __DIR__ . '/console_input.php';

use App\Models\Usuario;

if ($argc !== 2 || filter_var($argv[1] ?? '', FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Uso: php bin/reset_admin_password.php admin@dominio.com\n");
    exit(1);
}

$email = trim($argv[1]);
$usuario = Usuario::buscarPorEmail($email);
if ($usuario === null || $usuario['rol'] !== 'administrador') {
    fwrite(STDERR, "No existe un administrador activo con ese correo.\n");
    exit(1);
}

$password = aulasender_leer_contrasena("Nueva contraseña para {$email}: ");
if (strlen($password) < 10) {
    fwrite(STDERR, "La contraseña debe tener al menos 10 caracteres.\n");
    exit(1);
}

Usuario::restablecerPasswordAdministrador((int) $usuario['id'], $password);
fwrite(STDOUT, "Contraseña de administrador actualizada.\n");
