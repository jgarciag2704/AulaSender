<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$query = http_build_query(['buscar' => $busqueda, 'estado' => $filtro]);

$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = $paleta['campanas'];
// Qué falta para que esta campaña envíe (texto de ayuda por estado).
$siguientePaso = [
    'borrador' => 'Falta: abrir y pulsar «Preparar destinatarios»',
    'en_revision' => 'Falta: que un administrador la autorice',
    'autorizada' => 'Autorizada ✔ en cola: el worker la enviará',
    'en_envio' => 'El worker está enviando ahora',
    'pausada' => 'En pausa: se reanuda desde su pantalla',
    'completada' => 'Terminada: ver resultados en su pantalla',
    'cancelada' => 'Cancelada: no se envió nada',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Campañas</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">Campañas</h1>
        <p class="mt-1 text-sm text-slate-500">
          Flujo: borrador → preparar destinatarios → <strong>un administrador autoriza</strong> → el worker envía.
          Sin autorización no sale ni un mensaje.
        </p>
      </div>
      <a href="/contactos.php" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium hover:bg-slate-50">Gestionar contactos</a>
    </div>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php elseif ($flash ?? null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status"><?= $escape($flash) ?></div>
    <?php endif; ?>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h2 class="text-lg font-semibold">Nueva campaña</h2>
      <form method="post" class="mt-4 grid gap-4 lg:grid-cols-2">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="accion" value="crear">
        <div class="space-y-4">
          <label class="block text-sm font-medium">Nombre *
            <input name="nombre" required maxlength="150" value="<?= $escape($valores['nombre']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
          </label>
          <label class="block text-sm font-medium">Mensaje *
            <textarea name="mensaje" required rows="6" maxlength="4000" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal" placeholder="Hola {{nombre}}, te recordamos que tu ficha de {{matricula}}..."><?= $escape($valores['mensaje']) ?></textarea>
          </label>
          <p class="text-xs text-slate-500">
            Variables disponibles: <code>{{nombre}}</code>, <code>{{matricula}}</code>,
            <code>{{carrera}}</code>, <code>{{periodo}}</code>. Las variables vacías se sustituyen
            con texto vacío. Máximo 4000 caracteres.
          </p>
        </div>
        <div class="space-y-4">
          <fieldset class="rounded-lg border border-slate-200 p-4">
            <legend class="px-1 text-sm font-medium">Filtros de destinatarios</legend>
            <p class="mb-3 text-xs text-slate-500">Sin filtros se incluyen todos los contactos no excluidos.</p>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="text-sm font-medium">Nombre contiene
                <input name="filtro_nombre" maxlength="150" value="<?= $escape($valores['filtro_nombre']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
              </label>
              <label class="text-sm font-medium">Periodo exacto
                <input name="filtro_periodo" maxlength="100" value="<?= $escape($valores['filtro_periodo']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
              </label>
              <label class="text-sm font-medium sm:col-span-2">Carrera exacta
                <input name="filtro_carrera" maxlength="150" value="<?= $escape($valores['filtro_carrera']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
              </label>
            </div>
            <label class="mt-3 flex items-center gap-2 text-sm">
              <input type="checkbox" name="solo_con_matricula" value="1" class="rounded border-slate-300">
              Solo contactos con matrícula
            </label>
          </fieldset>
          <div class="text-sm text-slate-500">
            Las exclusiones y los teléfonos duplicados se aplican al preparar la campaña;
            verás los conteos antes de autorizar.
          </div>
          <button type="submit" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">Crear borrador</button>
        </div>
      </form>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <form method="get" class="flex flex-wrap gap-3 border-b border-slate-200 p-4">
        <input name="buscar" value="<?= $escape($busqueda) ?>" placeholder="Buscar por nombre..." class="min-w-64 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select name="estado" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
          <option value="todos" <?= $filtro === 'todos' ? 'selected' : '' ?>>Todos los estados</option>
          <?php foreach ($etiquetasEstado as $estado => [$etiqueta, ]): ?>
            <option value="<?= $estado ?>" <?= $filtro === $estado ? 'selected' : '' ?>><?= $escape($etiqueta) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">Filtrar</button>
      </form>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[840px] text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
              <th class="px-4 py-3">Campaña</th>
              <th class="px-4 py-3">Estado</th>
              <th class="px-4 py-3">Destinatarios</th>
              <th class="px-4 py-3">Autorización</th>
              <th class="px-4 py-3">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($resultado['campanas'] as $campana): ?>
              <?php [$etiqueta, $color] = $etiquetasEstado[$campana['estado']] ?? [$campana['estado'], 'bg-slate-100 text-slate-700']; ?>
              <tr>
                <td class="px-4 py-3">
                  <a href="/campana.php?id=<?= $escape($campana['id']) ?>" class="font-medium text-slate-900 hover:underline"><?= $escape($campana['nombre']) ?></a>
                  <div class="max-w-md truncate text-slate-500"><?= $escape($campana['mensaje']) ?></div>
                  <div class="mt-0.5 text-xs text-slate-400"><?= $escape($siguientePaso[$campana['estado']] ?? '') ?></div>
                </td>
                <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs <?= $color ?>"><?= $escape($etiqueta) ?></span></td>
                <td class="px-4 py-3">
                  <div><?= $escape($campana['total_destinatarios']) ?> destinados</div>
                  <div class="text-xs text-slate-500"><?= $escape($campana['pendientes']) ?> pendientes · <?= $escape($campana['total_excluidos']) ?> excluidos · <?= $escape($campana['total_duplicados_omitidos']) ?> duplicados</div>
                </td>
                <td class="px-4 py-3 text-xs text-slate-500">
                  <?php if ($campana['autorizado_en'] !== null): ?>
                    <?= $escape($campana['autorizado_en']) ?>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <td class="space-x-3 px-4 py-3 text-sm">
                  <a class="text-slate-700 underline" href="/campana.php?id=<?= $escape($campana['id']) ?>">
                    <?= $campana['estado'] === 'borrador' ? 'Continuar →' : ($campana['estado'] === 'en_revision' ? 'Revisar y autorizar →' : 'Abrir') ?>
                  </a>
                  <?php if (in_array($campana['estado'], ['borrador', 'cancelada'], true)): ?>
                    <form method="post" class="inline" onsubmit="return confirm('Eliminar la campaña y su selección de destinatarios.');">
                      <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                      <input type="hidden" name="accion" value="eliminar">
                      <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                      <button class="text-red-700 underline" type="submit">Eliminar</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($resultado['campanas'] === []): ?>
              <tr><td colspan="5" class="px-4 py-10 text-center text-slate-500">Aún no hay campañas. Crea la primera con el formulario superior.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
        <span><?= $escape($resultado['total']) ?> campañas · Página <?= $escape($pagina) ?> de <?= $escape($paginas) ?></span>
        <div class="flex gap-3">
          <?php if ($pagina > 1): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina - 1 ?>" class="underline">Anterior</a><?php endif; ?>
          <?php if ($pagina < $paginas): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina + 1 ?>" class="underline">Siguiente</a><?php endif; ?>
        </div>
      </div>
    </section>
  </main>
</body>
</html>
