<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$camposMapeo = [
    'nombre' => 'Nombre',
    'telefono' => 'Teléfono',
    'matricula' => 'Matrícula',
    'carrera' => 'Carrera',
    'periodo' => 'Periodo',
];
$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = array_map(static fn (array $d): string => $d[0], $paleta['importaciones']);
$coloresEstado = array_map(static fn (array $d): string => $d[1], $paleta['importaciones']);

$pasoActual = match (true) {
    $importacionSeleccionada === null => 1,
    $importacionSeleccionada['estado'] === 'subida' => 2,
    $importacionSeleccionada['estado'] === 'previsualizada' => 3,
    $importacionSeleccionada['estado'] === 'completada' => 4,
    default => 1,
};
$pasos = [1 => 'Subir archivo', 2 => 'Asignar columnas', 3 => 'Revisar', 4 => 'Terminar'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Importar contactos</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
    <div>
      <h1 class="text-2xl font-semibold">Importar contactos</h1>
      <p class="mt-1 text-sm text-slate-500">Cuatro pasos: subes el archivo, confirmas las columnas, revisas qué pasará y listo. Nada se guarda hasta el paso final.</p>
    </div>

    <!-- Indicador de pasos -->
    <ol class="flex items-center text-sm">
      <?php foreach ($pasos as $numero => $titulo): ?>
        <?php if ($numero > 1): ?><li aria-hidden="true" class="mx-2 h-px flex-1 <?= $pasoActual >= $numero ? 'bg-slate-400' : 'bg-slate-200' ?>"></li><?php endif; ?>
        <li class="flex items-center gap-2">
          <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold
            <?= $pasoActual > $numero ? 'bg-[#0b6b38] text-white' : ($pasoActual === $numero ? 'bg-acento' : 'bg-slate-200 text-slate-500') ?>">
            <?= $pasoActual > $numero ? '✓' : $numero ?>
          </span>
          <span class="<?= $pasoActual === $numero ? 'font-semibold text-slate-900' : 'text-slate-500' ?>"><?= $escape($titulo) ?></span>
        </li>
      <?php endforeach; ?>
    </ol>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php endif; ?>
    <?php if ($completada && $importacionSeleccionada !== null && $importacionSeleccionada['estado'] === 'completada'): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status">
        ✔ Importación terminada: <?= $escape($importacionSeleccionada['filas_importadas']) ?> contactos agregados.
      </div>
    <?php endif; ?>

    <!-- Paso 1 -->
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm <?= $pasoActual !== 1 ? 'opacity-75' : '' ?>">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="font-semibold">1 · Cargar archivo</h2>
          <p class="mt-1 text-sm text-slate-500">CSV o XLSX con una fila de encabezados (máx. 10 MB · 10,000 filas · primera hoja).</p>
        </div>
        <a href="/plantilla_importacion.php" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          ⬇ Descargar archivo de ejemplo
        </a>
      </div>
      <details class="mt-3 text-sm text-slate-600">
        <summary class="cursor-pointer font-medium text-slate-700">¿Qué columnas reconoce el archivo?</summary>
        <div class="mt-2 overflow-x-auto">
          <table class="w-full min-w-[560px] text-left text-sm">
            <thead class="text-xs uppercase text-slate-500">
              <tr><th class="py-2 pr-4">Campo</th><th class="py-2 pr-4">Obligatorio</th><th class="py-2">Encabezados que se detectan solos</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr><td class="py-2 pr-4 font-medium">Nombre</td><td class="py-2 pr-4 text-amber-700">sí *</td><td class="py-2">nombre · nombres · name · alumno · estudiante</td></tr>
              <tr><td class="py-2 pr-4 font-medium">Teléfono</td><td class="py-2 pr-4 text-amber-700">sí *</td><td class="py-2">telefono · celular · movil · whatsapp · phone</td></tr>
              <tr><td class="py-2 pr-4 font-medium">Matrícula</td><td class="py-2 pr-4">opcional</td><td class="py-2">matricula · enrollment · studentid</td></tr>
              <tr><td class="py-2 pr-4 font-medium">Carrera</td><td class="py-2 pr-4">opcional</td><td class="py-2">carrera · programa · program · degree</td></tr>
              <tr><td class="py-2 pr-4 font-medium">Periodo</td><td class="py-2 pr-4">opcional</td><td class="py-2">periodo · ciclo · term · semester</td></tr>
            </tbody>
          </table>
          <p class="mt-2 text-xs text-slate-500">Da igual el orden, los acentos o las mayúsculas; si algo no se detecta, podrás corregirlo en el paso 2. Los teléfonos pueden venir con espacios, paréntesis o guiones.</p>
        </div>
      </details>
      <form method="post" enctype="multipart/form-data" class="mt-4 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-4">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="accion" value="subir">
        <label class="min-w-64 flex-1 text-sm font-medium">Archivo
          <input type="file" name="archivo" required accept=".csv,.xlsx" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
        </label>
        <button type="submit" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">Subir y continuar →</button>
      </form>
      <?php if ($pasoActual > 1): ?>
        <p class="mt-2 text-xs text-slate-500">Ya tienes una importación en curso (<?= $escape($importacionSeleccionada['nombre_archivo']) ?>). Subir otro archivo iniciará una importación nueva; la en curso continúa abajo.</p>
      <?php endif; ?>
    </section>

    <?php if ($importacionSeleccionada !== null): ?>
      <section class="space-y-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="font-semibold">Archivo en proceso: <?= $escape($importacionSeleccionada['nombre_archivo']) ?></h2>
          <div class="flex items-center gap-2">
            <span class="rounded-full px-3 py-1 text-xs <?= $coloresEstado[$importacionSeleccionada['estado']] ?? 'bg-slate-100' ?>"><?= $escape($etiquetasEstado[$importacionSeleccionada['estado']] ?? $importacionSeleccionada['estado']) ?></span>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs"><?= strtoupper($escape($importacionSeleccionada['formato'])) ?></span>
          </div>
        </div>

        <?php if ($importacionSeleccionada['estado'] !== 'completada' && $importacionSeleccionada['estado'] !== 'fallida' && $encabezados !== []): ?>
          <!-- Paso 2 -->
          <div class="<?= $pasoActual === 2 ? '' : 'border-t border-slate-100 pt-4' ?>">
            <?php if ($pasoActual === 2): ?>
              <h3 class="font-medium">2 · Asignar columnas</h3>
              <p class="mt-1 text-sm text-slate-500">Elegí qué columna del archivo corresponde a cada dato. Las obligatorias no pueden quedar vacías.</p>
            <?php else: ?>
              <details>
                <summary class="cursor-pointer text-sm font-medium text-slate-700">2 · Ajustar columnas y regenerar la vista previa</summary>
            <?php endif; ?>
            <form method="post" class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
              <input type="hidden" name="accion" value="previsualizar">
              <input type="hidden" name="id" value="<?= $escape($importacionSeleccionada['id']) ?>">
              <?php foreach ($camposMapeo as $campo => $etiqueta): ?>
                <label class="text-sm font-medium"><?= $escape($etiqueta) ?><?= in_array($campo, ['nombre', 'telefono'], true) ? ' *' : '' ?>
                  <select name="mapeo[<?= $escape($campo) ?>]" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
                    <?php if (!in_array($campo, ['nombre', 'telefono'], true)): ?>
                      <option value="">No importar</option>
                    <?php endif; ?>
                    <?php foreach ($encabezados as $indice => $encabezado): ?>
                      <option value="<?= $indice ?>" <?= (string) ($mapeo[$campo] ?? '') === (string) $indice ? 'selected' : '' ?>>
                        <?= $escape($encabezado) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </label>
              <?php endforeach; ?>
              <div class="flex items-end">
                <button type="submit" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">
                  <?= $pasoActual === 2 ? 'Generar vista previa →' : 'Regenerar vista previa' ?>
                </button>
              </div>
            </form>
            <?php if ($pasoActual !== 2): ?></details><?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($analisis !== null && $importacionSeleccionada['estado'] === 'previsualizada'): ?>
          <!-- Paso 3 -->
          <div class="border-t border-slate-100 pt-4">
            <h3 class="font-medium">3 · Revisar y confirmar</h3>
            <div class="mt-3 rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] p-4 text-sm text-[#0b6b38]">
              Si confirmas ahora: se agregarán <strong><?= $escape($analisis['resumen']['listas']) ?> contactos</strong><?php
              if ($analisis['resumen']['duplicadas'] > 0): ?>; <strong><?= $escape($analisis['resumen']['duplicadas']) ?> duplicados se omitirán</strong> salvo que marques la casilla<?php endif; ?><?php
              if ($analisis['resumen']['excluidas'] > 0): ?>; los <?= $escape($analisis['resumen']['excluidas']) ?> números en lista de exclusión quedan bloqueados para campañas<?php endif; ?><?php
              if ($analisis['resumen']['invalidas'] > 0): ?>; <?= $escape($analisis['resumen']['invalidas']) ?> filas inválidas se descartan<?php endif; ?>.
            </div>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
              <?php foreach ([
                  'total' => 'Filas con datos',
                  'listas' => 'Se agregarán',
                  'duplicadas' => 'Duplicados',
                  'excluidas' => 'Excluidos',
                  'invalidas' => 'Inválidos',
              ] as $clave => $etiqueta): ?>
                <div class="rounded-lg bg-slate-50 p-3">
                  <div class="text-xs text-slate-500"><?= $escape($etiqueta) ?></div>
                  <div class="mt-1 text-xl font-semibold"><?= $escape($analisis['resumen'][$clave]) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="mt-3 overflow-x-auto rounded-lg border border-slate-200">
              <table class="w-full min-w-[800px] text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                  <tr><th class="px-3 py-2">Fila</th><th class="px-3 py-2">Nombre</th><th class="px-3 py-2">Teléfono</th><th class="px-3 py-2">Resultado</th><th class="px-3 py-2">Detalle</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <?php foreach ($analisis['vista_previa'] as $fila): ?>
                    <tr>
                      <td class="px-3 py-2"><?= $escape($fila['numero']) ?></td>
                      <td class="px-3 py-2"><?= $escape($fila['datos']['nombre']) ?></td>
                      <td class="px-3 py-2">
                        <?= $escape($fila['datos']['telefono']) ?>
                        <?php if (isset($fila['datos']['telefono_normalizado'])): ?><div class="text-xs text-slate-500"><?= $escape($fila['datos']['telefono_normalizado']) ?></div><?php endif; ?>
                      </td>
                      <td class="px-3 py-2">
                        <?php if ($fila['estado'] === 'invalida'): ?>
                          <span class="rounded-full bg-red-100 px-2 py-1 text-xs text-red-800">Inválida</span>
                        <?php elseif ($fila['estado'] === 'duplicada'): ?>
                          <span class="rounded-full bg-amber-100 px-2 py-1 text-xs text-amber-800">Duplicada</span>
                        <?php elseif ($fila['excluido']): ?>
                          <span class="rounded-full bg-slate-200 px-2 py-1 text-xs text-slate-700">Excluida</span>
                        <?php else: ?>
                          <span class="rounded-full bg-[#0b6b38]/10 px-2 py-1 text-xs text-[#0b6b38]">Se agregará</span>
                        <?php endif; ?>
                      </td>
                      <td class="px-3 py-2">
                        <?= $escape($fila['motivo']) ?>
                        <?php foreach ($fila['coincidencias'] as $coincidencia): ?>
                          <div class="text-xs text-slate-500">
                            <?php if (isset($coincidencia['id'])): ?>Contacto #<?= $escape($coincidencia['id']) ?> — <?= $escape($coincidencia['nombre']) ?>
                            <?php else: ?>Coincide con fila <?= $escape($coincidencia['fila']) ?><?php endif; ?>
                          </div>
                        <?php endforeach; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if ($analisis['vista_previa'] === []): ?>
                    <tr><td colspan="5" class="px-3 py-6 text-center text-slate-500">El archivo no contiene filas con datos.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
            <?php if (count($analisis['vista_previa']) === 50 && $analisis['resumen']['total'] > 50): ?>
              <p class="mt-2 text-xs text-slate-500">Se muestran las primeras 50 filas de <?= $escape($analisis['resumen']['total']) ?>; los conteos de arriba sí incluyen todo.</p>
            <?php endif; ?>

            <?php if ($analisis['resumen']['total'] > 0): ?>
              <form method="post" class="mt-4 rounded-lg border border-slate-200 p-4">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="accion" value="confirmar">
                <input type="hidden" name="id" value="<?= $escape($importacionSeleccionada['id']) ?>">
                <?php if ($analisis['resumen']['duplicadas'] > 0): ?>
                  <label class="mb-3 flex items-start gap-2 text-sm text-amber-900">
                    <input type="checkbox" name="incluir_duplicados" value="1" class="mt-1 rounded border-slate-300">
                    <span>Hay <strong><?= $escape($analisis['resumen']['duplicadas']) ?> duplicados</strong>. Déjalo sin marcar para omitirlos; márcalo solo si confirmas que deben guardarse como registros separados (no se fusionan contactos).</span>
                  </label>
                <?php endif; ?>
                <div class="flex flex-wrap items-center justify-between gap-3">
                  <p class="text-sm text-slate-500">Este paso sí guarda los contactos en la base.</p>
                  <button type="submit" class="rounded-lg bg-[#0b6b38] px-5 py-2.5 text-sm font-medium text-white hover:bg-[#095c30]">
                    ✔ Importar <?= $escape($analisis['resumen']['listas']) ?> contactos
                  </button>
                </div>
              </form>
            <?php else: ?>
              <p class="mt-3 text-sm text-slate-500">No hay filas válidas para importar; revisa el archivo o el mapeo.</p>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($importacionSeleccionada['estado'] === 'completada'): ?>
          <!-- Paso 4 -->
          <div class="border-t border-slate-100 pt-4">
            <h3 class="font-medium">4 · Listo — resultado de la importación</h3>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
              <?php foreach ([
                  'filas_total' => 'Filas con datos',
                  'filas_importadas' => 'Agregadas',
                  'filas_duplicadas' => 'Duplicadas',
                  'filas_excluidas' => 'Excluidas',
                  'filas_invalidas' => 'Inválidas',
              ] as $clave => $etiqueta): ?>
                <div class="rounded-lg bg-slate-50 p-3">
                  <div class="text-xs text-slate-500"><?= $escape($etiqueta) ?></div>
                  <div class="mt-1 text-xl font-semibold"><?= $escape($importacionSeleccionada[$clave]) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="mt-4 flex flex-wrap gap-3 text-sm">
              <a href="/contactos.php" class="rounded-lg border border-slate-300 px-4 py-2 hover:bg-slate-50">Ver los contactos</a>
              <a href="/campanas.php" class="rounded-lg bg-acento px-4 py-2 font-medium text-white hover-acento">Crear una campaña →</a>
              <a href="/importaciones.php" class="rounded-lg border border-slate-300 px-4 py-2 hover:bg-slate-50">Importar otro archivo</a>
            </div>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
      <div class="border-b border-slate-200 px-5 py-4">
        <h2 class="font-semibold">Historial de importaciones</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500">
            <tr><th class="px-4 py-3">Archivo</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Resultado</th><th class="px-4 py-3">Fecha</th><th class="px-4 py-3"></th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($importaciones as $registro): ?>
              <tr>
                <td class="px-4 py-3"><div class="font-medium"><?= $escape($registro['nombre_archivo']) ?></div><div class="text-xs text-slate-500"><?= $escape($registro['fuente_nombre']) ?></div></td>
                <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs <?= $coloresEstado[$registro['estado']] ?? 'bg-slate-100' ?>"><?= $escape($etiquetasEstado[$registro['estado']] ?? $registro['estado']) ?></span></td>
                <td class="px-4 py-3"><?= $escape($registro['filas_importadas']) ?> agregadas · <?= $escape($registro['filas_duplicadas']) ?> duplicadas · <?= $escape($registro['filas_invalidas']) ?> inválidas</td>
                <td class="px-4 py-3"><?= $escape($registro['creado_en']) ?></td>
                <td class="px-4 py-3"><a class="underline" href="/importaciones.php?id=<?= $escape($registro['id']) ?>">Abrir</a></td>
              </tr>
            <?php endforeach; ?>
            <?php if ($importaciones === []): ?><tr><td colspan="5" class="px-4 py-8 text-center text-slate-500">Aún no hay importaciones. Sube tu primer archivo arriba.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>
</body>
</html>
