<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = $paleta['campanas'];
$etiquetasDestinatario = $paleta['destinos'];
$destinoQuery = http_build_query(['id' => $campana['id'] ?? '', 'destinatarios' => $filtroEstado]);
$variablesCampana = $campana === null
    ? []
    : (json_decode((string) $campana['variables'], true) ?: []);

// Pasos del flujo de campaña.
$pasos = [1 => 'Crear borrador', 2 => 'Preparar destinatarios', 3 => 'Revisar', 4 => 'Autorizar', 5 => 'Envío'];
$pasoActual = match ($campana['estado'] ?? '') {
    'borrador' => 2,
    'en_revision' => 3,
    'autorizada' => 4,
    'en_envio', 'pausada' => 5,
    'completada' => 6,
    default => 0,
};
$urlCampana = '//' . ($_SERVER['HTTP_HOST'] ?? 'localhost:3005') . '/campana.php?id=' . (int) ($campana['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — <?= $escape($campana['nombre'] ?? 'Campaña') ?></title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-6xl space-y-6 px-4 py-8 sm:px-6">
    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php elseif ($mensaje !== null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status"><?= $escape($mensaje) ?></div>
    <?php endif; ?>

    <?php if ($campana === null): ?>
      <div class="rounded-xl border border-slate-200 bg-white p-8 text-center text-slate-500 shadow-sm">
        No hay campaña para mostrar.
        <a href="/campanas.php" class="mt-2 block text-[#0b6b38] underline">Volver al listado</a>
      </div>
    <?php else: ?>
      <?php [$etiqueta, $color] = $etiquetasEstado[$campana['estado']] ?? [$campana['estado'], 'bg-slate-100 text-slate-700']; ?>
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-2xl font-semibold"><?= $escape($campana['nombre']) ?></h1>
          <p class="mt-1 text-sm text-slate-500">
            Creada el <?= $escape($campana['creado_en']) ?> · actualizada el <?= $escape($campana['actualizado_en']) ?>
          </p>
        </div>
        <span class="rounded-full px-3 py-1 text-sm <?= $color ?>"><?= $escape($etiqueta) ?></span>
      </div>

      <?php if ($pasoActual > 0): ?>
        <ol class="flex items-center text-sm">
          <?php foreach ($pasos as $numero => $titulo): ?>
            <?php if ($numero > 1): ?><li aria-hidden="true" class="mx-2 h-px flex-1 <?= $pasoActual > $numero ? 'bg-slate-400' : 'bg-slate-200' ?>"></li><?php endif; ?>
            <li class="flex items-center gap-2">
              <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold
                <?= $pasoActual > $numero ? 'bg-[#0b6b38] text-white' : ($pasoActual === $numero ? 'bg-acento' : 'bg-slate-200 text-slate-500') ?>">
                <?= $pasoActual > $numero ? '✓' : $numero ?>
              </span>
              <span class="<?= $pasoActual === $numero ? 'font-semibold text-slate-900' : 'text-slate-500' ?>"><?= $escape($titulo) ?></span>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>

      <?php if ($campana['estado'] === 'borrador'): ?>
        <!-- Paso 1-2 -->
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h2 class="text-lg font-semibold">Paso 1 · Redacta y elige destinatarios</h2>
          <p class="mt-1 text-sm text-slate-500">Puedes guardar el borrador cuantas veces quieras: mientras no lo prepares y lo autorice un administrador, <strong>no se enviará nada</strong>.</p>
          <form method="post" class="mt-4 grid gap-4 lg:grid-cols-2">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
            <div class="space-y-4">
              <label class="block text-sm font-medium">Nombre *
                <input name="nombre" required maxlength="150" value="<?= $escape($campana['nombre']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
              </label>
              <label class="block text-sm font-medium">Mensaje *
                <textarea name="mensaje" required rows="7" maxlength="4000" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal" placeholder="Hola {{nombre}}, tu ficha {{matricula}} ya está disponible."><?= $escape($campana['mensaje']) ?></textarea>
              </label>
              <p class="text-xs text-slate-500">
                Variables: <code>{{nombre}}</code>, <code>{{matricula}}</code>, <code>{{carrera}}</code>, <code>{{periodo}}</code> — cada contacto recibirá su propio dato; si uno está vacío, simplemente se omite.
              </p>
            </div>
            <div class="space-y-4">
              <fieldset class="rounded-lg border border-slate-200 p-4">
                <legend class="px-1 text-sm font-medium">¿A quién? (opcional: todos los no excluidos)</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                  <label class="text-sm font-medium">Nombre contiene
                    <input name="filtro_nombre" maxlength="150" value="<?= $escape($campana['filtro_nombre'] ?? '') ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
                  </label>
                  <label class="text-sm font-medium">Periodo exacto
                    <input name="filtro_periodo" maxlength="100" value="<?= $escape($campana['filtro_periodo'] ?? '') ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
                  </label>
                  <label class="text-sm font-medium sm:col-span-2">Carrera exacta
                    <input name="filtro_carrera" maxlength="150" value="<?= $escape($campana['filtro_carrera'] ?? '') ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
                  </label>
                </div>
                <label class="mt-3 flex items-center gap-2 text-sm">
                  <input type="checkbox" name="solo_con_matricula" value="1" <?= (int) $campana['solo_con_matricula'] === 1 ? 'checked' : '' ?> class="rounded border-slate-300">
                  Solo contactos con matrícula
                </label>
              </fieldset>
              <div class="space-y-2">
                <button type="submit" name="accion" value="guardar" class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-medium hover:bg-slate-50 sm:w-auto">Guardar borrador</button>
                <button type="submit" name="accion" value="preparar" class="w-full rounded-lg bg-acento px-4 py-2.5 text-sm font-medium text-white hover-acento sm:w-auto">
                  Preparar destinatarios y revisar →
                </button>
                <p class="text-xs text-slate-500">«Preparar» guarda y arma la lista definitiva (excluye excluidos y teléfonos repetidos) para que la revises antes de autorizar.</p>
              </div>
            </div>
          </form>
        </section>
      <?php else: ?>
        <!-- Mensaje y selección (pasos 2-3) -->
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h2 class="text-lg font-semibold"><?= $campana['estado'] === 'en_revision' ? 'Paso 2 · Esto es lo que se enviará' : 'Mensaje y selección' ?></h2>
          <p class="mt-3 whitespace-pre-wrap rounded-lg bg-slate-50 p-4 text-sm"><?= $escape($campana['mensaje']) ?></p>
          <?php if ($variablesCampana !== []): ?>
            <p class="mt-2 text-xs text-slate-500">Variables: <?= $escape(implode(', ', array_map(static fn ($v) => '{{' . $v . '}}', $variablesCampana))) ?></p>
          <?php endif; ?>
          <dl class="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-6">
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Destinatarios</dt><dd class="mt-1 text-xl font-semibold"><?= $escape($campana['total_destinatarios']) ?></dd></div>
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Pendientes</dt><dd class="mt-1 text-xl font-semibold"><?= $escape($conteos['pendiente']) ?></dd></div>
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Enviados</dt><dd class="mt-1 text-xl font-semibold text-[#0b6b38]"><?= $escape($conteos['enviado']) ?></dd></div>
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Fallidos</dt><dd class="mt-1 text-xl font-semibold text-red-700"><?= $escape(max(0, $conteos['fallido'] - $conteos['incierto'])) ?></dd></div>
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Inciertos</dt><dd class="mt-1 text-xl font-semibold text-amber-700"><?= $escape($conteos['incierto']) ?></dd></div>
            <div class="rounded-lg border border-slate-200 p-3"><dt class="text-xs uppercase text-slate-500">Excluidos/Duplic.</dt><dd class="mt-1 text-xl font-semibold"><?= $escape($campana['total_excluidos']) ?> / <?= $escape($campana['total_duplicados_omitidos']) ?></dd></div>
          </dl>
          <div class="mt-4 space-y-4">
            <?php foreach ($muestra as $ejemplo): ?>
              <div class="rounded-lg border border-slate-200 p-4">
                <div class="text-xs text-slate-500">Así lo verá <?= $escape($ejemplo['nombre_contacto']) ?> (<?= $escape($ejemplo['telefono_normalizado']) ?>)</div>
                <div class="mt-1 whitespace-pre-wrap text-sm"><?= $escape($ejemplo['mensaje_renderizado']) ?></div>
              </div>
            <?php endforeach; ?>
            <?php if ($muestra === []): ?>
              <p class="text-sm text-slate-500">Esta campaña no tiene destinatarios materializados.</p>
            <?php endif; ?>
          </div>
          <div class="mt-4 text-xs text-slate-500">
            Filtros aplicados: nombre contiene “<?= $escape($campana['filtro_nombre'] ?? '') ?: '—' ?>” ·
            carrera “<?= $escape($campana['filtro_carrera'] ?? '') ?: '—' ?>” ·
            periodo “<?= $escape($campana['filtro_periodo'] ?? '') ?: '—' ?>” ·
            matrícula obligatoria: <?= (int) $campana['solo_con_matricula'] === 1 ? 'sí' : 'no' ?>
          </div>
        </section>

        <?php if ($campana['estado'] === 'en_revision'): ?>
          <!-- Paso 3-4: autorización -->
          <section class="rounded-xl border-2 border-[#0b6b38]/35 bg-white p-5 shadow-sm">
            <h2 class="text-lg font-semibold">Paso 3 · Autorizar el envío</h2>
            <div class="mt-2 rounded-lg bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]">
              Si se autoriza, <strong>el worker enviará este mensaje a <?= $escape($campana['total_destinatarios']) ?> destinatarios</strong>
              (los de arriba, ya con sus datos personales). Después del envío solo puedes cancelar lo pendiente, no retirar mensajes ya entregados.
            </div>

            <?php
            // La autorizacion exige haber revisado ESTA lista materializada:
            // «Volver a preparar» reemplaza los destinatarios, y una conversion
            // aspirante->contacto puede sumar filas despues de la revision.
            $detalleRevision = 'Revisión confirmada';
            if (!empty($campana['revision_usuario_nombre'])) {
                $detalleRevision .= ' por ' . $campana['revision_usuario_nombre'];
            }
            if (!empty($campana['revision_en'])) {
                $detalleRevision .= ' el ' . $campana['revision_en'];
            }
            $avisosRevision = [
                'al_dia' => [$detalleRevision, 'border-[#0b6b38]/25 bg-[#eaf7ee] text-[#0b6b38]'],
                'pendiente' => ['Falta confirmar la revisión de esta lista. Nadie puede autorizar el envío hasta que alguien la revise.', 'border-amber-300 bg-amber-50 text-amber-900'],
                'obsoleta' => ['La lista cambió desde la última revisión. Vuelve a confirmarla antes de autorizar: el conteo que se revisó ya no es el actual.', 'border-red-300 bg-red-50 text-red-800'],
            ];
            $avisoRevision = $avisosRevision[$estadoRevision] ?? $avisosRevision['pendiente'];
            ?>
            <div class="mt-3 rounded-lg border px-4 py-3 text-sm <?= $avisoRevision[1] ?>">
              <strong><?= $escape($avisoRevision[0]) ?></strong>
              <?php if ($estadoRevision !== 'al_dia'): ?>
                <form method="post" class="mt-2">
                  <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                  <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                  <input type="hidden" name="accion" value="revisar">
                  <button class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento" type="submit">
                    ✔ Confirmo que revisé estos <?= $escape($campana['total_destinatarios']) ?> destinatarios
                  </button>
                  <p class="mt-1 text-xs opacity-80">
                    Cuenta como revisión de los ejemplos de arriba (nombre, teléfono y mensaje ya renderizados).
                  </p>
                </form>
              <?php endif; ?>
            </div>

            <?php if ($esAdministrador): ?>
              <form method="post" class="mt-4 space-y-3">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="autorizar">
                <label class="flex items-start gap-2 text-sm">
                  <input type="checkbox" name="confirmar_autorizacion" value="1" required class="mt-0.5 rounded border-slate-300">
                  <span>Autorizo a AulaSender a enviar este mensaje a los <strong><?= $escape($campana['total_destinatarios']) ?> destinatarios</strong>. Confirmo que es comunicación institucional a la base autorizada de la escuela y que revisé los ejemplos de arriba.</span>
                </label>
                <label class="block text-sm font-medium">Nota para el registro (opcional)
                  <input name="nota_autorizacion" maxlength="255" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal" placeholder="Ej. Visto bueno de dirección — periodo 2026">
                </label>
                <button type="submit" <?= $estadoRevision === 'al_dia' ? '' : 'disabled' ?>
                        class="rounded-lg px-5 py-2.5 text-sm font-semibold text-white <?= $estadoRevision === 'al_dia' ? 'bg-[#0b6b38] hover:bg-[#095c30]' : 'bg-slate-300 cursor-not-allowed' ?>">
                  ✔ Autorizar envío
                </button>
                <?php if ($estadoRevision !== 'al_dia'): ?>
                  <p class="text-xs text-slate-500">
                    Bloqueado hasta confirmar la revisión de la lista (arriba).
                  </p>
                <?php endif; ?>
              </form>
            <?php else: ?>
              <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <strong>Solo un administrador puede autorizar</strong> (tú puedes preparar la campaña y revisar la lista).
                <ol class="mt-2 list-decimal list-inside space-y-1">
                  <li>Copia la dirección de esta pantalla y compártela con el administrador de AulaSender.</li>
                  <li>Él entra, revisa los ejemplos y marca la casilla de autorización.</li>
                  <li>Cuando aparezca «Autorizada», el worker empieza a enviar automáticamente.</li>
                </ol>
                <div class="mt-3 flex gap-2">
                  <input readonly value="<?= $escape($urlCampana) ?>" onclick="this.select()" class="flex-1 rounded-lg border border-amber-300 bg-white px-3 py-2 font-mono text-xs">
                  <button type="button" class="rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs hover:bg-amber-100"
                          onclick="navigator.clipboard?.writeText('<?= $escape($urlCampana) ?>'); this.textContent = '¡Copiada!'">Copiar</button>
                </div>
              </div>
            <?php endif; ?>

            <div class="mt-4 flex flex-wrap gap-2 border-t border-slate-100 pt-4">
              <form method="post" onsubmit="return confirm('¿Preparar de nuevo la selección? Reemplazará los destinatarios actuales.');">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="preparar">
                <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">↻ Volver a preparar</button>
              </form>
              <form method="post" onsubmit="return confirm('¿Devolver la campaña a borrador? Se descartará la selección actual.');">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="volver_borrador">
                <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">← Devolver a borrador</button>
              </form>
            </div>
          </section>
        <?php elseif ($campana['estado'] === 'autorizada'): ?>
          <section class="rounded-xl border-2 border-[#0b6b38]/35 bg-[#eaf7ee] p-5 text-sm text-[#0b6b38]">
            <h2 class="text-base font-semibold">✔ Paso 3 completado — campaña autorizada, en cola</h2>
            <p class="mt-1">
              Autorizada el <?= $escape($campana['autorizado_en']) ?><?= $campana['nota_autorizacion'] ? ' — nota: ' . $escape($campana['nota_autorizacion']) : '' ?>.
              Los <strong><?= $escape($conteos['pendiente']) ?> envíos pendientes</strong> los mandará el worker automáticamente,
              con pausa de seguridad entre mensajes. Puedes seguirla en tiempo real en
              <a href="/historial.php?campana=<?= (int) $campana['id'] ?>" class="font-medium underline">el historial</a>.
              Si necesitas detenerla: <em>Pausar</em> o <em>Cancelar</em> abajo.
            </p>
          </section>
        <?php elseif ($campana['estado'] === 'en_envio'): ?>
          <section class="rounded-xl border border-[#82d115]/40 bg-[#f3fbe8] p-5 text-sm text-[#3f6a0a]">
            <h2 class="text-base font-semibold">Paso 4 · Envío en marcha</h2>
            <p class="mt-1">
              Iniciada el <?= $escape($campana['iniciada_en'] ?? '—') ?>. Progreso:
              <?= $escape($conteos['enviado']) ?> enviados,
              <?= $escape($conteos['en_proceso']) ?> en proceso,
              <?= $escape($conteos['pendiente']) ?> pendientes,
              <?= $escape(max(0, $conteos['fallido'] - $conteos['incierto'])) ?> fallidos,
              <?= $escape($conteos['incierto']) ?> inciertos (el worker no los reenvía: revísalos en
              <a class="underline" href="/historial.php?campana=<?= (int) $campana['id'] ?>&estado=incierto">el historial</a>).
            </p>
          </section>
        <?php elseif ($campana['estado'] === 'pausada'): ?>
          <section class="rounded-xl border border-orange-200 bg-orange-50 p-5 text-sm text-orange-900">
            <h2 class="text-base font-semibold">Campaña pausada</h2>
            <p class="mt-1">El worker no reclamará nuevos destinos hasta reanudarla.</p>
          </section>
        <?php elseif ($campana['estado'] === 'completada'): ?>
          <section class="rounded-xl border border-[#0b6b38]/25 bg-[#eaf7ee] p-5 text-sm text-[#0b6b38]">
            <h2 class="text-base font-semibold">✔ Campaña terminada</h2>
            <p class="mt-1">
              Finalizada el <?= $escape($campana['finalizada_en'] ?? '—') ?>:
              <?= $escape($conteos['enviado']) ?> enviados,
              <?= $escape(max(0, $conteos['fallido'] - $conteos['incierto'])) ?> fallidos,
              <?= $escape($conteos['incierto']) ?> inciertos,
              <?= $escape($conteos['omitido']) ?> omitidos.
              <a class="underline font-medium" href="/historial.php?campana=<?= (int) $campana['id'] ?>">Ver historial de este envío</a>
            </p>
          </section>
        <?php endif; ?>

        <?php if (in_array($campana['estado'], ['borrador', 'en_revision', 'autorizada', 'en_envio', 'pausada', 'completada'], true)): ?>
          <section class="flex flex-wrap gap-2">
            <?php if (in_array($campana['estado'], ['autorizada', 'en_envio'], true)): ?>
              <form method="post" onsubmit="return confirm('¿Pausar la campaña? Los destinos ya iniciados terminarán su intento.');">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="pausar">
                <button class="rounded-lg border border-orange-300 bg-white px-4 py-2 text-sm text-orange-800 hover:bg-orange-50" type="submit">⏸ Pausar</button>
              </form>
            <?php elseif ($campana['estado'] === 'pausada'): ?>
              <form method="post">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="reanudar">
                <button class="rounded-lg border border-[#0b6b38]/35 bg-white px-4 py-2 text-sm text-[#0b6b38] hover:bg-[#eaf7ee]" type="submit">▶ Reanudar</button>
              </form>
            <?php endif; ?>
            <?php if (in_array($campana['estado'], ['en_revision', 'autorizada', 'en_envio', 'pausada'], true)): ?>
              <form method="post" onsubmit="return confirm('¿Cancelar la campaña? Sus envíos pendientes quedarán omitidos.');">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <input type="hidden" name="accion" value="cancelar">
                <button class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm text-red-700 hover:bg-red-50" type="submit">Cancelar campaña</button>
              </form>
            <?php endif; ?>
            <?php if (in_array($campana['estado'], ['borrador', 'cancelada'], true)): ?>
              <form method="post" action="/campanas.php" onsubmit="return confirm('¿Eliminar la campaña definitivamente?');">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="accion" value="eliminar">
                <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
                <button class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-red-700 hover:bg-slate-50" type="submit">Eliminar campaña</button>
              </form>
            <?php endif; ?>
          </section>
        <?php endif; ?>

        <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
          <form method="get" class="flex flex-wrap items-center gap-3 border-b border-slate-200 p-4">
            <h2 class="text-base font-semibold">Destinatarios (<?= $escape($resultado['total']) ?>)</h2>
            <select name="destinatarios" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
              <option value="todos" <?= $filtroEstado === 'todos' ? 'selected' : '' ?>>Todos</option>
              <?php foreach ($etiquetasDestinatario as $estado => [$etiqueta2, ]): ?>
                <option value="<?= $estado ?>" <?= $filtroEstado === $estado ? 'selected' : '' ?>><?= $escape($etiqueta2) ?> (<?= $escape($conteos[$estado]) ?>)</option>
              <?php endforeach; ?>
            </select>
            <input type="hidden" name="id" value="<?= $escape($campana['id']) ?>">
            <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm hover:bg-slate-50" type="submit">Filtrar</button>
          </form>
          <div class="overflow-x-auto">
            <table class="w-full min-w-[760px] text-left text-sm">
              <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                <tr>
                  <th class="px-4 py-3">Contacto</th>
                  <th class="px-4 py-3">Mensaje final</th>
                  <th class="px-4 py-3">Estado</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <?php foreach ($resultado['destinatarios'] as $destinatario): ?>
                  <?php [$etiqueta2, $color2] = $etiquetasDestinatario[$destinatario['estado']] ?? [$destinatario['estado'], 'bg-slate-100 text-slate-700']; ?>
                  <tr>
                    <td class="px-4 py-3">
                      <div class="font-medium"><?= $escape($destinatario['nombre_contacto']) ?></div>
                      <div class="text-slate-500"><?= $escape($destinatario['telefono_normalizado']) ?></div>
                    </td>
                    <td class="max-w-md px-4 py-3">
                      <div class="whitespace-pre-wrap text-slate-600"><?= $escape(mb_strimwidth($destinatario['mensaje_renderizado'], 0, 160, '…')) ?></div>
                    </td>
                    <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs <?= $color2 ?>"><?= $escape($etiqueta2) ?></span>
                      <?php if ((int) $destinatario['intentos'] > 0): ?>
                        <div class="mt-1 text-xs text-slate-500">intentos: <?= $escape($destinatario['intentos']) ?></div>
                      <?php endif; ?>
                      <?php if ((int) ($destinatario['incierto'] ?? 0) === 1): ?>
                        <div class="mt-1 text-xs font-medium text-amber-700">resultado incierto — revisar manualmente</div>
                      <?php endif; ?>
                      <?php if ($destinatario['ultimo_error']): ?>
                        <div class="mt-1 text-xs text-red-700"><?= $escape($destinatario['ultimo_error']) ?></div>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <?php if ($resultado['destinatarios'] === []): ?>
                  <tr><td colspan="3" class="px-4 py-10 text-center text-slate-500">No hay destinatarios para este filtro.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <div class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
            <span>Página <?= $escape($pagina) ?> de <?= $escape($paginas) ?></span>
            <div class="flex gap-3">
              <?php if ($pagina > 1): ?><a href="/campana.php?<?= $escape($destinoQuery) ?>&pagina=<?= $pagina - 1 ?>" class="underline">Anterior</a><?php endif; ?>
              <?php if ($pagina < $paginas): ?><a href="/campana.php?<?= $escape($destinoQuery) ?>&pagina=<?= $pagina + 1 ?>" class="underline">Siguiente</a><?php endif; ?>
            </div>
          </div>
        </section>
      <?php endif; ?>
    <?php endif; ?>
  </main>
</body>
</html>
