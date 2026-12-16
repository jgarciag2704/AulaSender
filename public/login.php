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
<title>UDL AulaSender — Iniciar sesión</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
<style id="estilos-marca"><?= App\Services\Marca::estilosCss() ?></style>
</head>
<body class="min-h-screen flex items-center justify-center" style="background:linear-gradient(160deg,#eef8f2 0%,#f8fafc 45%,#ffffff 100%);">
  <div class="w-full max-w-sm bg-white rounded-2xl shadow-sm border border-slate-200 border-t-4 border-t-[#0b6b38] p-8">
    <div class="mb-6 flex flex-col items-center text-center">
      <img src="/img/udl-logo.png" alt="Universidad de León" class="mb-4 h-20 w-auto">
      <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-[#0b6b38]/80">Universidad de León</p>
      <h1 class="mt-1 text-xl font-semibold text-slate-800">AulaSender</h1>
      <p class="mt-1 text-sm text-slate-500">Comunicación institucional · Inicia sesión</p>
    </div>

    <?php if ($error): ?>
      <div class="mb-4 rounded-lg border border-red-200 bg-red-50 text-red-700 text-sm px-3 py-2">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <form method="post" class="space-y-4">
      <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Correo</label>
        <input type="email" name="email" required autocomplete="username"
               class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#0b6b38] focus:border-[#0b6b38]">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-700 mb-1">Contraseña</label>
        <input type="password" name="password" required autocomplete="current-password"
               class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#0b6b38] focus:border-[#0b6b38]">
      </div>
      <button type="submit"
              class="w-full bg-[#0b6b38] hover:bg-[#095c30] text-white text-sm font-medium rounded-lg py-2.5">
        Entrar
      </button>
    </form>
    <p class="mt-6 text-center text-[11px] text-[#0b6b38]/70">Universidad de León · Comunicación institucional</p>
  </div>
</body>
</html>