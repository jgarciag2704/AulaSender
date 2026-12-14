<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\Auth;

if (Auth::usuarioAutenticado()) {
    header('Location: /dashboard.php');
} else {
    header('Location: /login.php');
}
exit;
