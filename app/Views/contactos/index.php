<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$query = http_build_query(['buscar' => $busqueda, 'estado' => $filtro]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Contactos</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">Contactos</h1>
        <p class="mt-1 text-sm text-slate-500">Administra registros y exclusiones; las coincidencias se revisan antes de guardar.</p>
        <p class="mt-1 text-xs text-slate-400">
          <strong>Excluir</strong> = no enviarle nada, pero conservar el registro · <strong>Eliminar</strong> = borrarlo de la lista
          (el historial de envíos conserva su copia).
        </p>
      </div>
      <a href="/importaciones.php" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium hover:bg-slate-50">Importar contactos</a>
    </div>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
        <?= $escape($error) ?>
        <?php if ($coincidencias !== []): ?>
          <ul class="mt-2 list-inside list-disc">
            <?php foreach ($coincidencias as $coincidencia): ?>
              <li>#<?= $escape($coincidencia['id']) ?> — <?= $escape($coincidencia['nombre']) ?> (<?= $escape($coincidencia['telefono_original']) ?>)</li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php elseif ($eliminado): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="status">Contacto eliminado de la lista. Si el número sigue excluido, no se volverá a cargar en importaciones.</div>
    <?php elseif ($guardado): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status">Cambios guardados.</div>
    <?php endif; ?>

    <section id="agregar" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h2 class="text-lg font-semibold"><?= $idEdicion === null ? 'Agregar contacto' : 'Editar contacto' ?></h2>
      <form method="post" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="accion" value="guardar">
        <input type="hidden" name="id" value="<?= $escape($idEdicion ?? '') ?>">
        <label class="text-sm font-medium">Nombre *
          <input name="nombre" required maxlength="150" value="<?= $escape($valores['nombre']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
        </label>
        <label class="text-sm font-medium">Teléfono *
          <input name="telefono_original" required maxlength="64" value="<?= $escape($valores['telefono_original']) ?>" placeholder="55 1234 5678 o +52..." class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
        </label>
        <label class="text-sm font-medium">Matrícula
          <input name="matricula" maxlength="100" value="<?= $escape($valores['matricula']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
        </label>
        <label class="text-sm font-medium">Carrera
          <input name="carrera" maxlength="150" value="<?= $escape($valores['carrera']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
        </label>
        <label class="text-sm font-medium">Periodo
          <input name="periodo" maxlength="100" value="<?= $escape($valores['periodo']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
        </label>
        <?php if ($coincidencias !== []): ?>
          <label class="flex items-center gap-2 self-end text-sm text-amber-800">
            <input type="checkbox" name="confirmar_coincidencia" value="1" class="rounded border-slate-300">
            Revisé las coincidencias y quiero conservar otro registro
          </label>
        <?php endif; ?>
        <div class="flex items-end gap-2">
          <button type="submit" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">Guardar</button>
          <?php if ($idEdicion !== null): ?><a href="/contactos.php" class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50">Cancelar</a><?php endif; ?>
        </div>
      </form>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <form method="get" class="flex flex-wrap gap-3 border-b border-slate-200 p-4">
        <input name="buscar" value="<?= $escape($busqueda) ?>" placeholder="Buscar nombre, teléfono, matrícula..." class="min-w-64 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select name="estado" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
          <option value="todos" <?= $filtro === 'todos' ? 'selected' : '' ?>>Todos</option>
          <option value="disponibles" <?= $filtro === 'disponibles' ? 'selected' : '' ?>>No excluidos</option>
          <option value="excluidos" <?= $filtro === 'excluidos' ? 'selected' : '' ?>>Excluidos</option>
        </select>
        <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">Filtrar</button>
      </form>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[900px] text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr>
              <th class="px-4 py-3">Nombre / teléfono</th>
              <th class="px-4 py-3">Matrícula</th>
              <th class="px-4 py-3">Carrera / periodo</th>
              <th class="px-4 py-3">Fuente</th>
              <th class="px-4 py-3">Estado</th>
              <th class="px-4 py-3">Acciones</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($resultado['contactos'] as $contacto): ?>
              <tr>
                <td class="px-4 py-3">
                  <div class="font-medium"><?= $escape($contacto['nombre']) ?></div>
                  <div class="text-slate-500"><?= $escape($contacto['telefono_original']) ?> · <?= $escape($contacto['telefono_normalizado']) ?></div>
                </td>
                <td class="px-4 py-3"><?= $escape($contacto['matricula'] ?? '') ?></td>
                <td class="px-4 py-3"><?= $escape($contacto['carrera'] ?? '') ?><div class="text-slate-500"><?= $escape($contacto['periodo'] ?? '') ?></div></td>
                <td class="px-4 py-3"><?= $escape($contacto['fuente_nombre'] ?? 'Sin fuente') ?></td>
                <td class="px-4 py-3">
                  <?php if ((int) $contacto['excluido'] === 1): ?>
                    <span class="rounded-full bg-amber-100 px-2 py-1 text-xs text-amber-800">Excluido</span>
                  <?php else: ?>
                    <span class="rounded-full bg-[#0b6b38]/10 px-2 py-1 text-xs text-[#0b6b38]">Disponible</span>
                  <?php endif; ?>
                </td>
                <td class="space-y-2 px-4 py-3">
                  <a class="block text-slate-700 underline" href="/contactos.php?editar=<?= $escape($contacto['id']) ?>">Editar</a>
                  <?php if ((int) $contacto['excluido'] === 1): ?>
                    <form method="post">
                      <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                      <input type="hidden" name="accion" value="reactivar">
                      <input type="hidden" name="id" value="<?= $escape($contacto['id']) ?>">
                      <button class="text-sm text-[#0b6b38] underline" type="submit">Quitar exclusión</button>
                    </form>
                  <?php else: ?>
                    <form method="post" class="flex gap-1">
                      <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                      <input type="hidden" name="accion" value="excluir">
                      <input type="hidden" name="id" value="<?= $escape($contacto['id']) ?>">
                      <input name="motivo" maxlength="255" placeholder="Motivo (opcional)" aria-label="Motivo de exclusión" class="w-36 rounded border border-slate-300 px-2 py-1 text-xs">
                      <button class="text-sm text-amber-800 underline" type="submit">Excluir</button>
                    </form>
                  <?php endif; ?>
                  <form method="post" onsubmit="return confirm('¿Eliminar a <?= $escape(addslashes($contacto['nombre'])) ?> de la lista de contactos? Esta acción no se puede deshacer.')">
                    <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                    <input type="hidden" name="accion" value="eliminar">
                    <input type="hidden" name="id" value="<?= $escape($contacto['id']) ?>">
                    <button class="text-sm text-red-700 underline" type="submit">Eliminar</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($resultado['contactos'] === []): ?>
              <tr>
                <td colspan="6" class="px-4 py-10 text-center text-slate-500">
                  <?php if ($busqueda === '' && $filtro === 'todos'): ?>
                    Todavía no hay contactos. La forma más rápida de llenar la lista es
                    <a href="/importaciones.php" class="font-medium text-[#0b6b38] underline">importar un archivo CSV/Excel</a>
                    (arriba puedes descargar el formato de ejemplo); también puedes
                    <a href="/contactos.php#agregar" class="font-medium text-[#0b6b38] underline">agregar uno manualmente</a>.
                  <?php else: ?>
                    No hay contactos para mostrar con esta búsqueda o filtro.
                  <?php endif; ?>
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
        <span><?= $escape($resultado['total']) ?> contactos · Página <?= $escape($pagina) ?> de <?= $escape($paginas) ?></span>
        <div class="flex gap-3">
          <?php if ($pagina > 1): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina - 1 ?>" class="underline">Anterior</a><?php endif; ?>
          <?php if ($pagina < $paginas): ?><a href="?<?= $escape($query) ?>&pagina=<?= $pagina + 1 ?>" class="underline">Siguiente</a><?php endif; ?>
        </div>
      </div>
    </section>
  </main>
</body>
</html>
