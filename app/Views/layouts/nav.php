<?php

declare(strict_types=1);

/**
 * Barra de navegación compartida por todas las pantallas.
 * Requiere: $usuario, $csrf. Muestra siempre los mismos enlaces; el único
 * extra es «WhatsApp» para administradores. La sección actual queda resaltada.
 */
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$rutaActual = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

$enlaces = [
    ['Panel', '/dashboard.php', ['/', '/dashboard.php']],
    ['Contactos', '/contactos.php', ['/contactos.php']],
    ['Aspirantes', '/aspirantes.php', ['/aspirantes.php', '/aspirante.php', '/aspirante_nuevo.php']],
    ['Importaciones', '/importaciones.php', ['/importaciones.php']],
    ['Campañas', '/campanas.php', ['/campanas.php', '/campana.php']],
    ['Historial', '/historial.php', ['/historial.php']],
];
if (($usuario['rol'] ?? '') === 'administrador') {
    $enlaces[] = ['WhatsApp', '/evolution.php', ['/evolution.php']];
    $enlaces[] = ['Ajustes', '/ajustes.php', ['/ajustes.php']];
}
?>
<style id="estilos-marca"><?= App\Services\Marca::estilosCss() ?></style>
<header class="border-b border-[#0b6b38]/10 bg-white/95 backdrop-blur-sm">
  <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-x-2 gap-y-2 px-4 py-3 sm:px-6">
    <a href="/dashboard.php" class="mr-3 flex items-center gap-3">
      <img src="/img/udl-logo.png" alt="Universidad de León" class="h-10 w-auto">
      <span class="hidden leading-tight sm:block">
        <span class="block text-[10px] font-semibold uppercase tracking-[0.16em] text-[#0b6b38]/80">Universidad de León</span>
        <span class="block text-sm font-semibold text-slate-800">AulaSender</span>
      </span>
    </a>
    <nav class="flex flex-wrap items-center gap-1 text-sm">
      <?php foreach ($enlaces as [$nombre, $href, $rutas]): ?>
        <?php $activo = in_array($rutaActual, $rutas, true); ?>
        <a href="<?= $href ?>"
           class="rounded-lg px-3 py-1.5 <?= $activo ? 'bg-acento font-medium' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900' ?>"
           <?= $activo ? 'aria-current="page"' : '' ?>><?= $nombre ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="ml-auto flex items-center gap-3 text-sm text-slate-500">
      <span class="hidden md:inline"><?= $escape($usuario['nombre'] ?? '') ?> <span class="text-xs">(<?= $escape($usuario['rol'] ?? '') ?>)</span></span>
      <form method="post" action="/logout.php">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf ?? '') ?>">
        <button class="rounded-lg border border-slate-200 px-3 py-1.5 text-slate-600 hover:bg-slate-50" type="submit">Salir</button>
      </form>
    </div>
  </div>
</header>
