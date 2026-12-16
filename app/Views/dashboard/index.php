<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$numero = static fn (mixed $valor): string => number_format((int) $valor, 0, '', ',');

$maxSerie = max(1, ...array_values(array_map(static fn (array $d): int => $d['enviados'] + $d['fallidos'], $serie)));

$paleta = require dirname(__DIR__) . '/layouts/paleta.php';
$etiquetasEstado = array_map(static fn (array $d): string => explode(' · ', $d[0])[0], $paleta['campanas']);
$coloresEstado = array_map(static fn (array $d): string => $d[1], $paleta['campanas']);
$etiquetasAccion = [
    'login' => 'Inicio de sesión',
    'logout' => 'Cierre de sesión',
    'contacto_creado' => 'Contacto creado',
    'contacto_actualizado' => 'Contacto actualizado',
    'contacto_excluido' => 'Contacto excluido',
    'contacto_reactivado' => 'Exclusión retirada',
    'campana_creada' => 'Campaña creada',
    'campana_actualizada' => 'Campaña editada',
    'campana_destinatarios_preparados' => 'Destinatarios preparados',
    'campana_autorizada' => 'Campaña autorizada',
    'campana_cancelada' => 'Campaña cancelada',
    'campana_pausada' => 'Campaña pausada',
    'campana_reanudada' => 'Campaña reanudada',
    'campana_completada' => 'Campaña completada (worker)',
    'campana_volvio_borrador' => 'Campaña devuelta a borrador',
    'campana_eliminada' => 'Campaña eliminada',
    'evolution_configuracion_actualizada' => 'Configuración de Evolution',
    'evolution_instancia_creada' => 'Instancia creada',
    'evolution_sesion_cerrada' => 'Sesión WhatsApp cerrada',
    'evolution_webhook_configurado' => 'Webhook configurado',
    'importacion_confirmada' => 'Importación confirmada',
    'historial_exportado' => 'Historial exportado',
];
$estadoWhatsApp = $paleta['whatsapp'][$instancia['estado_conexion'] ?? 'close'] ?? $paleta['whatsapp']['close'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Panel</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen text-slate-800" style="background:linear-gradient(180deg,#ecf8f1 0%,#f7faf8 260px,#f7faf8 100%);">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6">
    <section class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-[#0b6b38] via-[#128a49] to-[#7ec61a] p-6 text-white shadow-sm">
      <div class="absolute -right-8 -top-10 h-40 w-40 rounded-full bg-white/10"></div>
      <div class="absolute right-24 -bottom-10 h-32 w-32 rounded-full bg-[#d8f08a]/25"></div>
      <div class="absolute left-1/2 top-0 h-24 w-24 -translate-x-1/2 rounded-full bg-white/5"></div>
      <div class="relative flex flex-wrap items-end justify-between gap-4">
        <div>
          <p class="text-[11px] font-semibold uppercase tracking-[0.22em] text-white/80">Universidad de León</p>
          <h1 class="mt-1 text-2xl font-semibold tracking-tight sm:text-3xl">Panel de comunicación</h1>
          <p class="mt-2 max-w-2xl text-sm text-white/85">Métricas leídas de la base de datos; los inciertos requieren revisión manual.</p>
        </div>
        <?php if ($esAdministrador): ?>
          <span class="rounded-full border border-white/25 bg-white/15 px-3 py-1.5 text-xs font-medium text-white backdrop-blur-sm">
            WhatsApp: <?= $estadoWhatsApp[0] ?><?= ($numeroWa = App\Services\TelefonoNormalizer::paraMostrar($instancia['numero_vinculado'] ?? null)) ? ' · ' . $escape($numeroWa) : '' ?>
          </span>
        <?php endif; ?>
      </div>
    </section>

    <!-- Guía rápida: pensada para quien entra por primera vez -->
    <section class="rounded-xl border <?= ($contactos['total'] === 0 && $campanas['total'] === 0) ? 'border-[#0b6b38]/35 bg-[#eaf7ee]' : 'border-slate-200 bg-white' ?> p-5 shadow-sm">
      <div class="flex items-center gap-2"><span class="inline-block h-6 w-1.5 rounded-full bg-[#82d115]"></span><h2 class="text-base font-semibold text-slate-800">¿Cómo funciona AulaSender? · 4 pasos</h2></div>
      <p class="mt-2 text-sm text-slate-600">Así llega un mensaje a los WhatsApp de los alumnos. Nada se envía hasta el paso 4, y solo si un administrador lo autorizó.</p>
      <ol class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <li class="rounded-xl border border-[#0b6b38]/15 bg-gradient-to-br from-white to-[#f3fbf6] p-4 shadow-sm">
          <div class="flex items-center gap-2">
            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-acento text-xs font-semibold text-white">1</span>
            <a href="/importaciones.php" class="font-medium hover:underline">Sube tus contactos</a>
          </div>
          <p class="mt-2 text-xs text-slate-500">Archivo CSV/Excel con nombre y teléfono. Hay un botón para descargar el formato exacto.</p>
        </li>
        <li class="rounded-xl border border-[#0b6b38]/15 bg-gradient-to-br from-white to-[#f3fbf6] p-4 shadow-sm">
          <div class="flex items-center gap-2">
            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-acento text-xs font-semibold text-white">2</span>
            <a href="/campanas.php" class="font-medium hover:underline">Escribe la campaña</a>
          </div>
          <p class="mt-2 text-xs text-slate-500">Un mensaje con variables ({{nombre}}, {{matricula}}…) y filtros por carrera, periodo o matrícula.</p>
        </li>
        <li class="rounded-xl border border-[#0b6b38]/15 bg-gradient-to-br from-white to-[#f3fbf6] p-4 shadow-sm">
          <div class="flex items-center gap-2">
            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-acento text-xs font-semibold text-white">3</span>
            <a href="/campanas.php" class="font-medium hover:underline">Prepara y autoriza</a>
          </div>
          <p class="mt-2 text-xs text-slate-500">«Preparar» arma la lista final; un administrador la autoriza desde la campaña. Ese botón es el semáforo.</p>
        </li>
        <li class="rounded-xl border border-[#0b6b38]/15 bg-gradient-to-br from-white to-[#f3fbf6] p-4 shadow-sm">
          <div class="flex items-center gap-2">
            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-[#0b6b38] text-xs font-semibold text-white shadow-sm ring-4 ring-[#0b6b38]/10">4</span>
            <a href="/historial.php" class="font-medium hover:underline">Se envían solos</a>
          </div>
          <p class="mt-2 text-xs text-slate-500">Un proceso automático los manda uno por uno. El resultado, en el historial, filtrable y exportable.</p>
        </li>
      </ol>
      <?php if ($esAdministrador && ($instancia['estado_conexion'] ?? 'close') !== 'open'): ?>
        <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
          ⚠️ Antes de nada: <a href="/evolution.php" class="font-medium underline">vincula el número de WhatsApp</a> (paso 0), sin eso ningún envío puede salir.
        </p>
      <?php endif; ?>
    </section>

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Contactos</h2>
        <p class="mt-2 text-3xl font-semibold"><?= $numero($contactos['total']) ?></p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($contactos['disponibles']) ?> disponibles · <?= $numero($contactos['excluidos']) ?> excluidos</p>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Importaciones (30 días)</h2>
        <p class="mt-2 text-3xl font-semibold"><?= $numero($importaciones['total']) ?></p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($importaciones['completadas']) ?> completadas · <?= $numero($importaciones['filas']) ?> filas cargadas</p>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Campañas</h2>
        <p class="mt-2 text-3xl font-semibold"><?= $numero($campanas['total']) ?></p>
        <p class="mt-1 text-xs text-slate-500"><?= $numero($campanas['autorizada'] + $campanas['en_envio']) ?> listas o en envío · <?= $numero($campanas['completada']) ?> completadas</p>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xs uppercase text-slate-500">Mensajes</h2>
        <p class="mt-2 text-3xl font-semibold text-[#0b6b38]"><?= $numero($envios['enviados']) ?> <span class="text-sm font-normal text-slate-500">enviados</span></p>
        <p class="mt-1 text-xs text-slate-500">
          <?= $numero($envios['enviados_hoy']) ?> hoy ·
          <?= $numero($envios['pendientes']) ?> pendientes ·
          <?php if ($envios['exito_porcentaje'] !== null): ?>
            <?= $escape($envios['exito_porcentaje']) ?> % de éxito
          <?php else: ?>
            sin resultados aún
          <?php endif; ?>
        </p>
      </div>
    </section>

    <?php if ($envios['fallidos'] > 0 || $envios['inciertos'] > 0): ?>
      <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <?= $numero($envios['fallidos'] - $envios['inciertos']) ?> fallidos y <?= $numero($envios['inciertos']) ?> inciertos
        (resultado no confirmado). Los inciertos <strong>no se reenvían automáticamente</strong>; revísalos en el
        <a href="/historial.php?estado=incierto" class="underline font-medium">historial</a>.
      </div>
    <?php endif; ?>

    <div class="grid gap-6 lg:grid-cols-3">
      <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
        <div class="flex items-center gap-2"><span class="inline-block h-5 w-1.5 rounded-full bg-[#0b6b38]"></span><h2 class="text-base font-semibold text-slate-800">Actividad de envíos · Últimos 14 días</h2></div>
        <div class="mt-4 flex h-40 items-end gap-1">
          <?php foreach ($serie as $dia => $datos): ?>
            <?php
            $totalDia = $datos['enviados'] + $datos['fallidos'];
            $alto = (int) round($totalDia / $maxSerie * 100);
            $altoOk = $totalDia > 0 ? (int) round($datos['enviados'] / $totalDia * max(2, $alto)) : 0;
            $altoFall = $totalDia > 0 ? max(2, $alto) - $altoOk : 0;
            ?>
            <div class="group relative flex-1">
              <div class="mx-auto flex w-full flex-col-reverse rounded-t bg-slate-100" style="height:<?= max(2, $alto) ?>px">
                <?php if ($altoFall > 0): ?><div class="rounded-t bg-red-400" style="height:<?= $altoFall ?>px"></div><?php endif; ?>
                <?php if ($altoOk > 0): ?><div class="rounded-t bg-[#0b6b38]" style="height:<?= $altoOk ?>px"></div><?php endif; ?>
              </div>
              <p class="mt-1 hidden whitespace-nowrap text-center text-[10px] text-slate-600 group-hover:block">
                <?= $escape(date('d/m', strtotime($dia))) ?>: <?= $datos['enviados'] ?> ok · <?= $datos['fallidos'] ?> fall
              </p>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="mt-2 text-xs text-slate-500">Verde: enviados · Rojo: fallidos. Escala relativa al día con más actividad (<?= $numero($maxSerie) ?>).</p>
      </section>

      <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-center gap-2"><span class="inline-block h-5 w-1.5 rounded-full bg-[#82d115]"></span><h2 class="text-base font-semibold text-slate-800">Campañas por estado</h2></div>
        <ul class="mt-3 space-y-2 text-sm">
          <?php foreach ($etiquetasEstado as $estado => $etiqueta): ?>
            <li class="flex items-center justify-between">
              <span class="rounded-full px-2 py-0.5 text-xs <?= $coloresEstado[$estado] ?>"><?= $etiqueta ?></span>
              <span class="font-medium"><?= $numero($campanas[$estado]) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
      <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center gap-2 border-b border-slate-200 px-5 py-4"><span class="inline-block h-5 w-1.5 rounded-full bg-[#0b6b38]"></span><h2 class="text-base font-semibold text-slate-800">Campañas recientes</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
          <?php foreach ($campanasRecientes as $campana): ?>
            <li class="px-5 py-3">
              <div class="flex items-center justify-between gap-3">
                <a href="/campana.php?id=<?= $escape($campana['id']) ?>" class="font-medium hover:underline"><?= $escape($campana['nombre']) ?></a>
                <span class="rounded-full px-2 py-0.5 text-xs <?= $coloresEstado[$campana['estado']] ?? 'bg-slate-100' ?>"><?= $escape($etiquetasEstado[$campana['estado']] ?? $campana['estado']) ?></span>
              </div>
              <?php $total = max(1, (int) $campana['total_destinatarios']); ?>
              <div class="mt-2 h-2 w-full overflow-hidden rounded bg-slate-100">
                <div class="h-full bg-[#0b6b38]" style="width:<?= min(100, (int) round((int) $campana['enviados'] / $total * 100)) ?>%"></div>
              </div>
              <p class="mt-1 text-xs text-slate-500">
                <?= $numero($campana['enviados']) ?>/<?= $numero($campana['total_destinatarios']) ?> enviados
                <?php if ((int) $campana['fallidos'] > 0): ?> · <?= $numero((int) $campana['fallidos'] - (int) $campana['inciertos']) ?> fallidos<?php endif; ?>
                <?php if ((int) $campana['inciertos'] > 0): ?> · <span class="text-amber-700"><?= $numero($campana['inciertos']) ?> inciertos</span><?php endif; ?>
              </p>
            </li>
          <?php endforeach; ?>
          <?php if ($campanasRecientes === []): ?>
            <li class="px-5 py-8 text-center text-slate-500">Aún no hay campañas. <a class="underline text-[#0b6b38] font-medium" href="/campanas.php">Crear la primera</a></li>
          <?php endif; ?>
        </ul>
      </section>

      <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center gap-2 border-b border-slate-200 px-5 py-4"><span class="inline-block h-5 w-1.5 rounded-full bg-[#82d115]"></span><h2 class="text-base font-semibold text-slate-800">Actividad reciente</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
          <?php foreach ($actividad as $evento): ?>
            <li class="flex items-center justify-between gap-3 px-5 py-3">
              <div>
                <div><?= $escape($etiquetasAccion[$evento['accion']] ?? str_replace('_', ' ', $evento['accion'])) ?></div>
                <div class="text-xs text-slate-500"><?= $escape($evento['usuario_nombre'] ?? 'Sistema') ?> · <?= $escape($evento['creado_en']) ?></div>
              </div>
              <span class="shrink-0 text-xs text-slate-400"><?= $escape($evento['entidad']) ?></span>
            </li>
          <?php endforeach; ?>
          <?php if ($actividad === []): ?>
            <li class="px-5 py-8 text-center text-slate-500">Sin actividad registrada.</li>
          <?php endif; ?>
        </ul>
      </section>
    </div>
  </main>
</body>
</html>
