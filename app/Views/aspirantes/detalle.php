<?php

declare(strict_types=1);

use App\Models\Aspirante;
use App\Models\AspiranteActividad;

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = $paleta['aspirantes'];
$etiquetasAutorizacion = $paleta['aspirantes_autorizacion'];

$estadoActual = (string) ($aspirante['estado'] ?? 'nuevo');
[$etiquetaEstado, $colorEstado] = $etiquetasEstado[$estadoActual] ?? [$estadoActual, 'bg-slate-100 text-slate-700'];
$autorizacionActual = (string) ($aspirante['autorizacion_whatsapp'] ?? 'no_autorizado');
[$etiquetaAuth, $colorAuth] = $etiquetasAutorizacion[$autorizacionActual] ?? ['—', 'bg-slate-100 text-slate-600'];
$id = (int) ($aspirante['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — <?= $escape($aspirante['nombre'] ?? 'Aspirante') ?></title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php elseif ($mensaje !== null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status"><?= $escape($mensaje) ?></div>
    <?php endif; ?>

    <?php if ($aspirante === null): ?>
      <div class="rounded-xl border border-slate-200 bg-white p-8 text-center text-slate-500 shadow-sm">
        No hay aspirante que mostrar.
        <a href="/aspirantes.php" class="mt-2 block text-[#0b6b38] underline">Volver al listado</a>
      </div>
    <?php else: ?>

    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold"><?= $escape($aspirante['nombre']) ?></h1>
        <p class="mt-1 text-sm text-slate-500">
          <?= $escape($aspirante['telefono_original']) ?>
          <span class="text-slate-400">(<?= $escape($aspirante['telefono_normalizado']) ?>)</span>
          <?php if (!empty($aspirante['escuela_procedencia'])): ?>
            · <?= $escape($aspirante['escuela_procedencia']) ?>
          <?php endif; ?>
        </p>
        <p class="mt-1 text-xs text-slate-400">
          Alta <?= $escape($aspirante['creado_en']) ?>
          <?php if (!empty($aspirante['creado_por_nombre'])): ?> por <?= $escape($aspirante['creado_por_nombre']) ?><?php endif; ?>
          · actualizado <?= $escape($aspirante['actualizado_en']) ?>
        </p>
      </div>
      <div class="flex flex-col items-start gap-2 sm:items-end">
        <span class="rounded-full px-3 py-1 text-sm <?= $colorEstado ?>"><?= $escape($etiquetaEstado) ?></span>
        <span class="rounded-full px-3 py-1 text-xs <?= $colorAuth ?>"><?= $escape($etiquetaAuth) ?></span>
      </div>
    </div>

    <?php if ($duplicados !== []): ?>
      <section class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <h2 class="font-semibold">Posibles duplicados</h2>
        <p class="mt-1 text-xs">
          <?= count($duplicados) ?> aspirante(s) comparten huella de nombre+teléfono o el mismo número.
          Revísalos antes de seguir registrando a esta persona.
        </p>
        <ul class="mt-2 space-y-1 text-sm">
          <?php foreach ($duplicados as $duplicado): ?>
            <li>
              <a class="underline font-medium" href="/aspirante.php?id=<?= (int) $duplicado['id'] ?>">
                #<?= $escape($duplicado['id']) ?> · <?= $escape($duplicado['nombre']) ?>
              </a>
              <span class="text-xs">(<?= $escape($duplicado['telefono_normalizado']) ?> ·
                <?= $escape($duplicado['estado']) ?> · alta <?= $escape(substr((string) $duplicado['creado_en'], 0, 10)) ?>)</span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <div class="grid gap-6 lg:grid-cols-2">

      <!-- Carreras de interés -->
      <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-base font-semibold">Carreras de interés</h2>
        <div class="mt-3 flex flex-wrap gap-2">
          <?php if ($carreras === []): ?>
            <p class="text-sm text-slate-500">No marcó ninguna carrera.</p>
          <?php endif; ?>
          <?php foreach ($carreras as $carrera): ?>
            <span class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-sm">
              <?= $escape($carrera['nombre']) ?>
              <?php if ((int) $carrera['activo'] !== 1): ?><span class="text-xs text-amber-700">(fuera de catálogo)</span><?php endif; ?>
            </span>
          <?php endforeach; ?>
        </div>

        <details class="mt-4 border-t border-slate-100 pt-4">
          <summary class="cursor-pointer text-sm font-medium text-slate-700">Actualizar carreras marcadas</summary>
          <form method="post" class="mt-3 space-y-3">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="accion" value="carreras">
            <div class="grid gap-2 sm:grid-cols-2">
              <?php $marcadas = array_map(static fn (array $c): int => (int) $c['id'], $carreras); ?>
              <?php foreach ($carrerasCatalogo as $carrera): $cid = (int) $carrera['id']; ?>
                <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-slate-900 has-[:checked]:bg-slate-50">
                  <input type="checkbox" name="carreras[]" value="<?= $cid ?>" class="mt-0.5 rounded border-slate-300"
                         <?= in_array($cid, $marcadas, true) ? 'checked' : '' ?>>
                  <span><?= $escape($carrera['nombre']) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
            <label class="block text-sm font-medium">Motivo del cambio *
              <input name="nota" required maxlength="200"
                     class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
            </label>
            <button class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento" type="submit">Guardar carreras</button>
          </form>
        </details>
      </section>

      <!-- Autorización de WhatsApp -->
      <section class="rounded-xl border <?= $autorizacionActual === 'autorizado' ? 'border-[#0b6b38]/35' : 'border-slate-200' ?> bg-white p-5 shadow-sm">
        <h2 class="text-base font-semibold">Autorización para WhatsApp</h2>
        <p class="mt-1 text-sm text-slate-500">
          Independiente del estado de seguimiento. Un aspirante <em>interesado</em> no está autorizado por
          eso: solo se le escribe si aquí figura «Autorizado».
        </p>

        <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
          <div class="rounded-lg bg-slate-50 p-3">
            <dt class="text-xs uppercase text-slate-500">Estado</dt>
            <dd class="mt-1 font-medium"><?= $escape($etiquetaAuth) ?></dd>
          </div>
          <div class="rounded-lg bg-slate-50 p-3">
            <dt class="text-xs uppercase text-slate-500">Registrada</dt>
            <dd class="mt-1">
              <?= $escape($aspirante['autorizacion_fecha'] ?? '—') ?>
              <?php if (!empty($aspirante['autorizacion_usuario_nombre'])): ?>
                <div class="text-xs text-slate-500">por <?= $escape($aspirante['autorizacion_usuario_nombre']) ?></div>
              <?php endif; ?>
            </dd>
          </div>
          <div class="rounded-lg bg-slate-50 p-3 col-span-2">
            <dt class="text-xs uppercase text-slate-500">Medio de evidencia</dt>
            <dd class="mt-1"><?= $escape($aspirante['autorizacion_medio'] ?? '—') ?></dd>
          </div>
        </dl>

        <?php if ($autorizacionActual !== 'autorizado'): ?>
          <form method="post" class="mt-4 space-y-3 border-t border-slate-100 pt-4">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="accion" value="autorizar">
            <label class="block text-sm font-medium">¿Cómo se obtuvo la autorización? *
              <select name="medio" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
                <option value="verbal">Verbal (lo dijo al personal)</option>
                <option value="escrito">Escrito (firma o casilla en el formato)</option>
                <option value="sistema">Registrada en el sistema</option>
              </select>
            </label>
            <label class="block text-sm font-medium">Evidencia disponible *
              <input name="nota" required maxlength="200"
                     placeholder="Ej. marcó la casilla del formato y firmó"
                     class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
            </label>
            <button class="rounded-lg bg-[#0b6b38] px-4 py-2 text-sm font-medium text-white hover:bg-[#095c30]" type="submit">
              Registrar autorización
            </button>
          </form>
        <?php else: ?>
          <form method="post" class="mt-4 space-y-3 border-t border-slate-100 pt-4">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="accion" value="revocar">
            <label class="block text-sm font-medium">Motivo de la revocación *
              <input name="nota" required maxlength="200" placeholder="Ej. pidió que no le escriban"
                     class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
            </label>
            <button class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm text-red-700 hover:bg-red-50" type="submit">
              Revocar autorización
            </button>
          </form>
        <?php endif; ?>

        <p class="mt-3 text-xs text-slate-500">
          Falta la redacción aprobada por la universidad para el aviso de privacidad. Mientras no exista,
          esta pantalla registra el hecho y su evidencia, pero no sustituye el aviso de privacidad.
        </p>
      </section>
    </div>

    <!-- Conversion a contacto -->
    <?php $contactoVinculado = (int) ($aspirante['contacto_id'] ?? 0); ?>
    <?php if ($contactoVinculado > 0): ?>
      <section class="rounded-xl border border-[#0b6b38]/35 bg-[#eaf7ee] p-5 text-sm text-[#0b6b38]">
        <h2 class="text-base font-semibold">✔ Convertido en contacto</h2>
        <p class="mt-1">
          Está vinculado al contacto <strong>#<?= $contactoVinculado ?></strong>
          <?php if (!empty($aspirante['contacto_nombre'])): ?>
            (<?= $escape($aspirante['contacto_nombre']) ?> · <?= $escape($aspirante['contacto_telefono'] ?? '') ?>)
          <?php endif; ?>.
          <?php if (!empty($aspirante['convertido_en'])): ?>
            El <?= $escape($aspirante['convertido_en']) ?>.
          <?php endif; ?>
        </p>
        <p class="mt-2 text-xs">
          Este expediente y el contacto son registros separados: los datos del papel quedan aquí y
          el contacto es el que usa la maquinaria de campañas. No se fusionan ni se sincronizan.
        </p>
        <a class="mt-3 inline-block rounded-lg border border-[#0b6b38]/35 bg-white px-4 py-2 text-sm text-[#0b6b38] hover:bg-[#eaf7ee]"
           href="/contactos.php?buscar=<?= $escape($aspirante['telefono_normalizado'] ?? '') ?>">Ver en Contactos</a>
      </section>
    <?php elseif ($aspirante['estado'] !== 'inscrito'): ?>
      <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-base font-semibold">Conversión a contacto</h2>
        <p class="mt-1 text-sm text-slate-500">
          Todavía no disponible: solo se da de alta como contacto al aspirante
          <strong>inscrito</strong>. Cuando se confirme la inscripción, cambia el estado a
          «Inscrito» y aquí aparecerá la opción.
        </p>
      </section>
    <?php else: ?>
      <section class="rounded-xl border-2 border-[#0b6b38]/35 bg-white p-5 shadow-sm">
        <h2 class="text-base font-semibold">Paso final: darlo de alta como contacto</h2>

        <?php if ($conversion['excluido']): ?>
          <div class="mt-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            Este teléfono está en la lista de <strong>exclusiones</strong>. Al convertirlo quedará en
            Contactos, pero <strong>no recibirá ningún mensaje</strong> hasta que se retire la exclusión.
          </div>
        <?php endif; ?>

        <div class="mt-3 rounded-lg bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]">
          <?php if ($conversion['estado'] === 'vincular'): ?>
            Ya existe un contacto con este teléfono
            <?php foreach ($conversion['candidatos'] as $candidato): ?>
              (<strong>#<?= (int) $candidato['id'] ?></strong> · <?= $escape($candidato['nombre']) ?>)
            <?php endforeach; ?>.
            <strong>Se va a enlazar a ese contacto, sin crear un duplicado.</strong>
          <?php else: ?>
            No hay ningún contacto con este teléfono: se creará uno nuevo con el nombre y el número
            de este aspirante.
          <?php endif; ?>
          <ul class="mt-2 list-disc list-inside text-xs">
            <li>Matrícula, periodo y carrera quedan vacíos a propósito: este expediente no los tiene.</li>
            <li>El contacto entra en las campañas de alumnos que se preparen de ahora en adelante.</li>
            <li>Esta acción no envía ningún mensaje ni modifica campañas ya preparadas.</li>
          </ul>
        </div>

        <form method="post" class="mt-4 space-y-3">
          <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
          <input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="convertir">
          <label class="block text-sm font-medium">Cómo se confirmó la inscripción *
            <input name="nota" required maxlength="200" placeholder="Ej. inscrito en el sistema escolar el 14/12, folio 2026-114"
                   class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
          </label>
          <button class="rounded-lg bg-[#0b6b38] px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#095c30]" type="submit">
            Convertir en contacto
          </button>
        </form>
      </section>
    <?php endif; ?>

    <!-- Seguimiento -->
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h2 class="text-base font-semibold">Seguimiento</h2>
      <div class="mt-4 grid gap-5 md:grid-cols-2">
        <form method="post" class="space-y-3 rounded-lg border border-slate-200 p-4">
          <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
          <input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="cambiar_estado">
          <label class="block text-sm font-medium">Cambiar estado
            <select name="estado" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
              <?php foreach (Aspirante::ESTADOS as $valor): ?>
                <option value="<?= $valor ?>" <?= $valor === $estadoActual ? 'selected' : '' ?>>
                  <?= $escape($etiquetasEstado[$valor][0]) ?><?= $valor === $estadoActual ? ' (actual)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="block text-sm font-medium">Nota
            <input name="nota" maxlength="200" placeholder="Obligatoria si cierra el seguimiento"
                   class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
          </label>
          <button class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento" type="submit">Guardar estado</button>
        </form>

        <form method="post" class="space-y-3 rounded-lg border border-slate-200 p-4">
          <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
          <input type="hidden" name="id" value="<?= $id ?>">
          <input type="hidden" name="accion" value="proxima_accion">
          <label class="block text-sm font-medium">Próxima acción
            <input type="date" name="proxima_accion" value="<?= $escape(substr((string) ($aspirante['proxima_accion_at'] ?? ''), 0, 10)) ?>"
                   class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
          </label>
          <p class="text-xs text-slate-500">
            Solo ordena la lista «Pendientes de hoy». No se enviará ningún recordatorio.
          </p>
          <button class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento" type="submit">Guardar fecha</button>
        </form>
      </div>

      <form method="post" class="mt-4 space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="accion" value="actividad">
        <div class="grid gap-3 sm:grid-cols-[8rem_1fr]">
          <label class="block text-sm font-medium">Tipo
            <select name="tipo" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
              <?php foreach (AspiranteActividad::TIPOS_MANUALES as $tipo): ?>
                <option value="<?= $tipo ?>"><?= $escape(AspiranteActividad::ETIQUETAS[$tipo]) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="block text-sm font-medium">Qué pasó *
            <input name="detalle" required maxlength="500" placeholder="Ej. llamé, pidió que le escriban en enero"
                   class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
          </label>
        </div>
        <label class="block text-sm font-medium">Dejar próxima acción para
          <input type="date" name="proxima_accion"
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal text-sm">
        </label>
        <button class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento" type="submit">Registrar actividad</button>
      </form>
    </section>

    <!-- Historial -->
    <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <h2 class="border-b border-slate-200 px-5 py-4 text-base font-semibold">
        Historial <span class="text-sm font-normal text-slate-500">(<?= $escape(count($actividades)) ?> registros)</span>
      </h2>
      <ul class="divide-y divide-slate-100">
        <?php foreach ($actividades as $actividad): ?>
          <li class="px-5 py-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <span class="text-sm font-medium"><?= $escape(AspiranteActividad::ETIQUETAS[$actividad['tipo']] ?? $actividad['tipo']) ?></span>
              <span class="text-xs text-slate-400">
                <?= $escape($actividad['creado_en']) ?> · <?= $escape($actividad['usuario_nombre'] ?? 'Sistema') ?>
              </span>
            </div>
            <?php if (!empty($actividad['valor_anterior']) || !empty($actividad['valor_nuevo'])): ?>
              <div class="mt-1 text-xs text-slate-600">
                <?= $escape($actividad['valor_anterior'] ?? '—') ?> → <strong><?= $escape($actividad['valor_nuevo'] ?? '—') ?></strong>
              </div>
            <?php endif; ?>
            <?php if (!empty($actividad['detalle'])): ?>
              <p class="mt-1 text-sm text-slate-600"><?= $escape($actividad['detalle']) ?></p>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
        <?php if ($actividades === []): ?>
          <li class="px-5 py-8 text-center text-sm text-slate-500">Sin actividades registradas.</li>
        <?php endif; ?>
      </ul>
    </section>

    <?php endif; ?>
  </main>
</body>
</html>
