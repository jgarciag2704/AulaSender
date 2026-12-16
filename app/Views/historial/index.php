<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetas = $paleta['destinos'];
$parametros = array_filter([
    'campana' => $filtros['campana_id'],
    'estado' => $filtros['estado'],
    'desde' => $filtros['desde'],
    'hasta' => $filtros['hasta'],
    'buscar' => $filtros['buscar'],
], static fn ($v): bool => $v !== null && $v !== '');
$baseQuery = $parametros === [] ? '' : '&' . http_build_query($parametros);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Historial de envíos</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">Historial de envíos</h1>
        <p class="mt-1 text-sm text-slate-500">Cada destino de cada campaña con su resultado real. El filtro de fechas aplica a la fecha de envío.</p>
      </div>
      <a href="?exportar=csv<?= $baseQuery ?>" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">Exportar CSV</a>
    </div>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php endif; ?>

    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <form method="get" class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4">
        <label class="text-sm font-medium">Campaña
          <select name="campana" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
            <option value="">Todas</option>
            <?php foreach ($campanas as $campana): ?>
              <option value="<?= $escape($campana['id']) ?>" <?= (int) ($filtros['campana_id'] ?? 0) === (int) $campana['id'] ? 'selected' : '' ?>>
                <?= $escape($campana['nombre']) ?> (<?= $escape($campana['estado']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="text-sm font-medium">Estado
          <select name="estado" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
            <option value="">Todos</option>
            <?php foreach ($etiquetas as $valor => [$etiqueta, ]): ?>
              <option value="<?= $valor ?>" <?= $filtros['estado'] === $valor ? 'selected' : '' ?>><?= $etiqueta ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="text-sm font-medium">Enviado desde
          <input type="date" name="desde" value="<?= $escape($filtros['desde'] ?? '') ?>" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
        </label>
        <label class="text-sm font-medium">hasta
          <input type="date" name="hasta" value="<?= $escape($filtros['hasta'] ?? '') ?>" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
        </label>
        <label class="min-w-48 flex-1 text-sm font-medium">Buscar
          <input name="buscar" value="<?= $escape($filtros['buscar'] ?? '') ?>" placeholder="Contacto, teléfono o campaña" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
        </label>
        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">Filtrar</button>
        <a href="/historial.php" class="rounded-lg px-2 py-2 text-sm text-slate-500 hover:text-slate-800">Limpiar</a>
      </form>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[980px] text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
              <th class="px-4 py-3">Contacto</th>
              <th class="px-4 py-3">Campaña</th>
              <th class="px-4 py-3">Estado</th>
              <th class="px-4 py-3">Intentos</th>
              <th class="px-4 py-3">Enviado</th>
              <th class="px-4 py-3">Detalle</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($resultado['destinatarios'] as $destinatario): ?>
              <?php
              $estadoClave = ((int) $destinatario['incierto'] === 1) ? 'incierto' : $destinatario['estado'];
              [$etiqueta, $color] = $etiquetas[$estadoClave] ?? [$destinatario['estado'], 'bg-slate-100'];
              ?>
              <tr>
                <td class="px-4 py-3">
                  <div class="font-medium"><?= $escape($destinatario['nombre_contacto']) ?></div>
                  <div class="text-slate-500"><?= $escape($destinatario['telefono_normalizado']) ?></div>
                </td>
                <td class="px-4 py-3">
                  <a class="underline text-slate-700" href="/campana.php?id=<?= $escape($destinatario['campana_id']) ?>"><?= $escape($destinatario['campana_nombre']) ?></a>
                </td>
                <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs <?= $color ?>"><?= $escape($etiqueta) ?></span></td>
                <td class="px-4 py-3"><?= $escape($destinatario['intentos']) ?></td>
                <td class="px-4 py-3 text-slate-600"><?= $escape($destinatario['enviado_en'] ?? '—') ?></td>
                <td class="max-w-xs px-4 py-3 text-xs text-slate-500">
                  <?php if ($destinatario['ultimo_error']): ?>
                    <span class="text-red-700"><?= $escape($destinatario['ultimo_error']) ?></span>
                  <?php endif; ?>
                  <?php if ($destinatario['evolution_message_id']): ?>
                    <div class="truncate font-mono" title="<?= $escape($destinatario['evolution_message_id']) ?>"><?= $escape($destinatario['evolution_message_id']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($resultado['destinatarios'] === []): ?>
              <tr><td colspan="6" class="px-4 py-10 text-center text-slate-500">No hay envíos que coincidan con los filtros.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
        <span><?= $escape($resultado['total']) ?> resultados · Página <?= $escape($pagina) ?> de <?= $escape($paginas) ?></span>
        <div class="flex gap-3">
          <?php if ($pagina > 1): ?><a href="?pagina=<?= $pagina - 1 ?><?= $baseQuery ?>" class="underline">Anterior</a><?php endif; ?>
          <?php if ($pagina < $paginas): ?><a href="?pagina=<?= $pagina + 1 ?><?= $baseQuery ?>" class="underline">Siguiente</a><?php endif; ?>
        </div>
      </div>
    </section>
  </main>
</body>
</html>
