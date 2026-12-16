<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$numero = static fn (mixed $valor): string => number_format((int) $valor, 0, '', ',');
$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = $paleta['aspirantes'];
$etiquetasAutorizacion = $paleta['aspirantes_autorizacion'];
$query = http_build_query(['buscar' => $busqueda, 'estado' => $estado, 'carrera' => $carreraId]);
$hoy = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Aspirantes</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">Aspirantes</h1>
        <p class="mt-1 text-sm text-slate-500">
          Captación de personas interesadas en ingresar. Separadas de los contactos:
          registrar a alguien aquí no lo mete en las campañas de alumnos.
        </p>
      </div>
      <a href="/aspirante_nuevo.php" class="rounded-lg bg-acento px-4 py-2.5 text-sm font-medium text-white hover-acento">
        + Registrar aspirante
      </a>
    </div>

    <?php if ($flash ?? null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status">
        <?= $escape($flash) ?>
      </div>
    <?php endif; ?>

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Aspirantes</h2>
        <p class="mt-2 text-3xl font-semibold"><?= $numero($resumen['total']) ?></p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($resumen['hoy']) ?> hoy · <?= $numero($resumen['periodo']) ?> en 30 días</p>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Por atender hoy</h2>
        <p class="mt-2 text-3xl font-semibold <?= $resumen['pendientes_hoy'] > 0 ? 'text-amber-700' : '' ?>"><?= $numero($resumen['pendientes_hoy']) ?></p>
        <a href="/aspirantes.php?estado=pendientes_hoy" class="mt-1 block text-xs text-[#0b6b38] underline">Ver la lista de hoy</a>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Autorizados WhatsApp</h2>
        <p class="mt-2 text-3xl font-semibold text-[#0b6b38]"><?= $numero($resumen['autorizados']) ?></p>
        <p class="mt-1 text-xs text-slate-500">
          <?= $numero(max(0, $resumen['total'] - $resumen['autorizados'])) ?> sin autorización registrada
        </p>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Cerrados</h2>
        <p class="mt-2 text-3xl font-semibold"><?= $numero($resumen['inscritos']) ?> <span class="text-sm font-normal text-slate-500">inscritos</span></p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($resumen['no_interesados']) ?> no interesados</p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($resumen['convertidos']) ?> dados de alta como contacto</p>
      </div>
    </section>

    <?php if ($topCarreras !== []): ?>
      <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-sm font-semibold">Carreras más marcadas (30 días)</h2>
        <ul class="mt-3 flex flex-wrap gap-2 text-xs">
          <?php $maximo = max(1, (int) $topCarreras[0]['cantidad']); ?>
          <?php foreach ($topCarreras as $fila): ?>
            <li class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5">
              <?= $escape($fila['nombre']) ?>
              <span class="ml-1 font-semibold text-slate-700"><?= $escape($fila['cantidad']) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <form method="get" class="flex flex-wrap items-end gap-3 border-b border-slate-200 p-4">
        <label class="min-w-56 flex-1 text-sm font-medium">Buscar
          <input name="buscar" value="<?= $escape($busqueda) ?>" maxlength="100"
                 placeholder="Nombre, teléfono o escuela"
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
        </label>
        <label class="text-sm font-medium">Estado
          <select name="estado" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
            <option value="">Todos</option>
            <option value="pendientes_hoy" <?= $estado === 'pendientes_hoy' ? 'selected' : '' ?>>Pendientes de hoy</option>
            <?php foreach ($etiquetasEstado as $valor => [$etiqueta, ]): ?>
              <option value="<?= $valor ?>" <?= $estado === $valor ? 'selected' : '' ?>><?= $escape($etiqueta) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="text-sm font-medium">Carrera
          <select name="carrera" class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
            <option value="">Todas</option>
            <?php foreach ($carreras as $carrera): ?>
              <option value="<?= (int) $carrera['id'] ?>" <?= $carreraId === (int) $carrera['id'] ? 'selected' : '' ?>>
                <?= $escape($carrera['nombre']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">Filtrar</button>
        <a href="/aspirantes.php" class="rounded-lg px-2 py-2 text-sm text-slate-500 hover:text-slate-800">Limpiar</a>
      </form>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[900px] text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
              <th class="px-4 py-3">Aspirante</th>
              <th class="px-4 py-3">Carreras</th>
              <th class="px-4 py-3">Seguimiento</th>
              <th class="px-4 py-3">WhatsApp</th>
              <th class="px-4 py-3">Registró</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($resultado['aspirantes'] as $fila): ?>
              <?php
              [$etiqueta, $color] = $etiquetasEstado[$fila['estado']] ?? [$fila['estado'], 'bg-slate-100 text-slate-700'];
              [$etiquetaAuth, $colorAuth] = $etiquetasAutorizacion[$fila['autorizacion_whatsapp']] ?? ['—', 'bg-slate-100 text-slate-600'];
              $vencida = $fila['proxima_accion_at'] !== null && (string) $fila['proxima_accion_at'] <= $hoy . ' 23:59:59';
              ?>
              <tr>
                <td class="px-4 py-3">
                  <a class="font-medium text-slate-900 hover:underline" href="/aspirante.php?id=<?= (int) $fila['id'] ?>">
                    <?= $escape($fila['nombre']) ?>
                  </a>
                  <div class="text-slate-500"><?= $escape($fila['telefono_original']) ?></div>
                  <div class="text-xs text-slate-400"><?= $escape($fila['escuela_procedencia'] ?? '') ?></div>
                  <?php if ((int) $fila['tiene_gemelo'] === 1): ?>
                    <div class="mt-0.5 text-xs font-medium text-amber-700">posible duplicado</div>
                  <?php endif; ?>
                </td>
                <td class="max-w-xs px-4 py-3">
                  <?php
                  $carrerasFila = $carrerasPorAspirante[(int) $fila['id']] ?? [];
                  if ($carrerasFila === []) {
                      echo '<span class="text-xs text-slate-400">sin carreras</span>';
                  }
                  ?>
                  <?php foreach (array_slice($carrerasFila, 0, 3) as $carreraFila): ?>
                    <span class="mr-1 inline-block rounded bg-slate-100 px-1.5 py-0.5 text-xs"><?= $escape($carreraFila['nombre']) ?></span>
                  <?php endforeach; ?>
                  <?php if (count($carrerasFila) > 3): ?>
                    <span class="text-xs text-slate-500">+<?= count($carrerasFila) - 3 ?></span>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3">
                  <span class="rounded-full px-2 py-1 text-xs <?= $color ?>"><?= $escape($etiqueta) ?></span>
                  <?php if ($fila['proxima_accion_at'] !== null): ?>
                    <div class="mt-1 text-xs <?= $vencida ? 'font-medium text-amber-700' : 'text-slate-500' ?>">
                      <?= $vencida ? 'atender: ' : 'próxima: ' ?><?= $escape(substr((string) $fila['proxima_accion_at'], 0, 16)) ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3">
                  <span class="rounded-full px-2 py-1 text-xs <?= $colorAuth ?>"><?= $escape($etiquetaAuth) ?></span>
                </td>
                <td class="px-4 py-3 text-xs text-slate-500">
                  <div><?= $escape($fila['creado_por_nombre'] ?? '—') ?></div>
                  <div class="text-slate-400"><?= $escape(substr((string) $fila['creado_en'], 0, 16)) ?></div>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($resultado['aspirantes'] === []): ?>
              <tr>
                <td colspan="5" class="px-4 py-10 text-center text-slate-500">
                  <?php if ($busqueda === '' && $estado === '' && $carreraId === null): ?>
                    Todavía no hay aspirantes. Empieza con
                    <a href="/aspirante_nuevo.php" class="font-medium text-[#0b6b38] underline">registrar el primero</a>.
                  <?php else: ?>
                    Ningún aspirante coincide con la búsqueda o los filtros.
                  <?php endif; ?>
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
        <span><?= $escape($resultado['total']) ?> aspirantes · Página <?= $escape($pagina) ?> de <?= $escape($paginas) ?></span>
        <div class="flex gap-3">
          <?php if ($pagina > 1): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina - 1 ?>" class="underline">Anterior</a><?php endif; ?>
          <?php if ($pagina < $paginas): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina + 1 ?>" class="underline">Siguiente</a><?php endif; ?>
        </div>
      </div>
    </section>
  </main>
</body>
</html>
