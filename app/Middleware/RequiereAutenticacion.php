<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth;

final class RequiereAutenticacion
{
    public static function manejar(): void
    {
        if (!Auth::usuarioAutenticado()) {
            header('Location: /login.php');
            exit;
        }
    }

    public static function requiereAdministrador(): void
    {
        self::manejar();
        if (!Auth::esAdministrador()) {
            http_response_code(403);
            echo 'Acceso restringido a administradores.';
            exit;
        }
    }
}
