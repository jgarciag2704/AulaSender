<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\Auth;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
    http_response_code(403);
    exit('Solicitud inválida.');
}

Auth::cerrarSesion();
header('Location: /login.php');
exit;
