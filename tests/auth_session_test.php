<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\Auth;

function assertTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$token = Auth::tokenCsrf();
assertTest(Auth::validarCsrf($token), 'Debe aceptar el token CSRF vigente.');
assertTest(!Auth::validarCsrf('token-invalido'), 'Debe rechazar un token CSRF incorrecto.');
assertTest(!Auth::validarCsrf(null), 'Debe rechazar un token CSRF ausente.');

$_SESSION['usuario_id'] = 1;
$_SESSION['_ultima_actividad'] = time()
    - max(1, (int) env('SESSION_LIFETIME_MINUTES', 120)) * 60
    - 1;
Auth::iniciarSesionSegura();

assertTest(!Auth::usuarioAutenticado(), 'Debe cerrar una sesión inactiva.');
assertTest(
    Auth::tokenCsrf() !== $token,
    'Debe descartar el token CSRF de una sesión vencida.'
);

session_destroy();
fwrite(STDOUT, "OK: CSRF y vencimiento de sesión.\n");
