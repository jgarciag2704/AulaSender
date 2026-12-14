<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\Auth;

if (Auth::usuarioAutenticado()) {
    header('Location: /dashboard.php');
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
        $error = 'Sesión inválida, recarga la página e intenta de nuevo.';
    } else {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($email === '' || $password === '') {
            $error = 'Captura tu correo y contraseña.';
        } elseif (Auth::intentarLogin($email, $password)) {
            header('Location: /dashboard.php');
            exit;
        } elseif (Auth::$esperaPendiente > 0) {
            // Mensaje distinto y honesto: no son credenciales malas, es una espera.
            $minutos = (int) ceil(Auth::$esperaPendiente / 60);
            $error = 'Demasiados intentos fallidos. Espera ' . $minutos
                . ' ' . ($minutos === 1 ? 'minuto' : 'minutos') . ' antes de intentar de nuevo.';
        } else {
            $error = 'Credenciales incorrectas.';
        }
    }
}

$csrf = Auth::tokenCsrf();
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AulaSender — Iniciar sesión</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 min-h-screen flex items-center justify-center">
  <div class="w-full max-w-sm bg-white rounded-xl shadow-sm border border-slate-200 p-8">
    <h1 class="text-xl font-semibold text-slate-800 mb-1">AulaSender</h1>
    <p class="text-sm text-slate-500 mb-6">Inicia sesión para continuar</p>

    <?php if ($error): ?>
      <div class="mb-4 rounded-lg bg-red-50 text-red-700 text-sm px-3 py-2">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <form method="post" class="space-y-4">
      <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Correo</label>
        <input type="email" name="email" required
               class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Contraseña</label>
        <input type="password" name="password" required
               class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
      </div>
      <button type="submit"
              class="w-full bg-slate-800 hover:bg-slate-700 text-white text-sm font-medium rounded-lg py-2">
        Entrar
      </button>
    </form>
  </div>
</body>
</html>
