<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Ajustes</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6">
    <div>
      <h1 class="text-2xl font-semibold">Ajustes</h1>
      <p class="mt-1 text-sm text-slate-500">Preferencias de esta instalación. Los cambios aplican a todas las pantallas y a todos los usuarios.</p>
    </div>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php elseif ($mensaje !== null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status"><?= $escape($mensaje) ?></div>
    <?php endif; ?>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h2 class="font-semibold">Color de marca</h2>
      <p class="mt-1 text-sm text-slate-500">
        Tiñe los botones principales, la pestaña activa de la navegación y los pasos de las guías.
        Los estados usan los tonos institucionales UDL (verde = completado/conectado, lima = en proceso, ámbar = espera decisión, rojo = error).
      </p>

      <div class="mt-4 grid gap-2 sm:grid-cols-4">
        <?php foreach (App\Services\Marca::PRESETS as $nombre => $hex): ?>
          <button type="button" data-color="<?= $escape($hex) ?>"
                  class="preset flex items-center gap-2 rounded-lg border p-2 text-left text-xs hover:bg-slate-50 <?= strtolower($acentoActual) === strtolower($hex) ? 'border-slate-900 ring-1 ring-slate-300' : 'border-slate-200' ?>">
            <span class="h-6 w-6 shrink-0 rounded-md border border-black/10" style="background:<?= $escape($hex) ?>"></span>
            <span><?= $escape($nombre) ?></span>
          </button>
        <?php endforeach; ?>
      </div>

      <form method="post" class="mt-5 flex flex-wrap items-end gap-4 border-t border-slate-100 pt-5" id="form-color">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="accion" value="guardar_color">
        <label class="text-sm font-medium">Color personalizado
          <input type="color" name="color_acento" id="selector-color" value="<?= $escape($acentoActual) ?>"
                 class="mt-1 block h-11 w-24 cursor-pointer rounded-lg border border-slate-300 bg-white p-1 font-normal">
        </label>
        <span class="pb-2 font-mono text-sm text-slate-500" id="etiqueta-color"><?= $escape($acentoActual) ?></span>
        <div class="flex items-center gap-3">
          <button type="submit" class="rounded-lg bg-acento hover-acento px-4 py-2 text-sm font-medium" id="boton-guardar-color">Aplicar color</button>
        </div>
      </form>

      <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
        <h3 class="text-xs font-semibold uppercase text-slate-500">Vista previa en vivo</h3>
        <div class="mt-3 flex flex-wrap items-center gap-4 text-sm">
          <nav class="flex gap-1 rounded-lg bg-white p-1 text-xs" id="previa-nav"></nav>
          <button type="button" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium">Guardar borrador</button>
          <button type="button" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium">✔ Autorizar envío</button>
          <span class="flex items-center gap-1 text-xs text-slate-500">paso actual
            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-acento text-xs font-semibold">2</span>
          </span>
        </div>
      </div>

      <form method="post" class="mt-4 border-t border-slate-100 pt-4" onsubmit="return confirm('¿Volver al color institucional UDL (verde)?')">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="accion" value="restaurar">
        <button type="submit" class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50">Restaurar color institucional UDL</button>
      </form>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-500 shadow-sm">
      <h2 class="font-semibold text-slate-700">Otros ajustes</h2>
      <ul class="mt-2 list-disc list-inside space-y-1">
        <li>La vinculación del número de WhatsApp se administra en <a href="/evolution.php" class="text-[#0b6b38] underline">WhatsApp</a>.</li>
        <li>Los usuarios se crean por línea de comandos (<code>bin/create_admin.php</code>); la gestión desde el panel está prevista para el despliegue.</li>
        <li>Esta instalación atiende a <strong>una sola escuela</strong>: no hay tenants ni personalización por usuario. Si alguna vez se requiere multi-escuela, la tabla <code>ajustes_app</code> es el punto de partida para agregar el scope.</li>
      </ul>
    </section>
  </main>

<script>
  const input = document.getElementById('selector-color');
  const etiqueta = document.getElementById('etiqueta-color');
  const previaNav = document.getElementById('previa-nav');
  const items = ['Panel', 'Contactos', 'Importaciones', 'Campañas', 'Historial'];
  function oscurecer(hex) {
    const n = parseInt(hex.slice(1), 16);
    const r = Math.round(((n >> 16) & 255) * 0.8), g = Math.round(((n >> 8) & 255) * 0.8), b = Math.round((n & 255) * 0.8);
    return '#' + ((r << 16) | (g << 8) | b).toString(16).padStart(6, '0');
  }
  function pintar() {
    document.documentElement.style.setProperty('--acento', input.value);
    document.documentElement.style.setProperty('--acento-oscuro', oscurecer(input.value));
    etiqueta.textContent = input.value;
    previaNav.innerHTML = '';
    items.forEach((nombre, i) => {
      const a = document.createElement('span');
      a.textContent = nombre;
      a.className = 'rounded-lg px-2 py-1 ' + (i === 3 ? 'bg-acento font-medium' : 'text-slate-500');
      previaNav.appendChild(a);
    });
  }
  input.addEventListener('input', pintar);
  document.querySelectorAll('.preset').forEach(b => b.addEventListener('click', () => { input.value = b.dataset.color; pintar(); }));
  pintar();
</script>
</body>
</html>
