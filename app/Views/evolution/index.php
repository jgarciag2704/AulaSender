<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$hayConfig = $instancia !== null;
$estado = $configuracion['estado_conexion'];

// Semáforo + explicación en lenguaje llano.
$visual = match ($estado) {
    'open' => [
        'punto' => 'bg-[#eaf7ee]0',
        'chip' => 'bg-[#0b6b38]/10 text-[#0b6b38]',
        'titulo' => 'Conectado y listo para enviar',
        'texto' => 'Los mensajes de las campañas autorizadas saldrán por este número de WhatsApp.',
    ],
    'connecting' => [
        'punto' => 'bg-amber-500',
        'chip' => 'bg-amber-100 text-amber-800',
        'titulo' => 'Conectando…',
        'texto' => 'Si ya escaneaste el QR, espera unos segundos y pulsa «Comprobar conexión».',
    ],
    default => [
        'punto' => 'bg-slate-300',
        'chip' => 'bg-slate-100 text-slate-600',
        'titulo' => $hayConfig ? 'WhatsApp sin vincular' : 'Sin configurar todavía',
        'texto' => $hayConfig
            ? 'Para poder enviar campañas hay que vincular el número escaneando un QR desde este teléfono.'
            : 'Primero guarda la configuración más abajo; después vincula el número con el QR.',
    ],
};

$accionPrimaria = match (true) {
    !$hayConfig => null,
    $estado === 'open' => ['consultar_estado', 'Comprobar conexión'],
    $estado === 'connecting' => ['consultar_estado', 'Comprobar si ya conectó'],
    default => ['crear_instancia', 'Vincular WhatsApp (mostrar QR)'],
};

$accionesAvanzadas = [
    ['probar', 'Probar la API', 'Verifica que AulaSender alcanza Evolution y que la credencial es válida. No envía mensajes.'],
    ['crear_instancia', 'Crear o recuperar la instancia', 'Vuelve a registrar esta instancia en Evolution o, si ya existe, te muestra su estado o un QR nuevo.'],
    ['reiniciar_instancia', 'Reiniciar la conexión', 'Útil si el teléfono quedó desconectado o la sesión se colgó. No desvincula el número.'],
    ['configurar_webhook', 'Configurar webhook', 'Le dice a Evolution que avise a AulaSender cuando cambie la conexión o venza el QR.'],
    ['cerrar_sesion', 'Desvincular este número', 'Cierra la sesión de WhatsApp en Evolution. Habría que escanear el QR otra vez para volver a enviar.'],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Conexión de WhatsApp</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6">
    <div>
      <h1 class="text-2xl font-semibold">Conexión de WhatsApp</h1>
      <p class="mt-1 text-sm text-slate-500">Aquí se vincula el número institucional que enviará las campañas. Un solo número a la vez.</p>
    </div>

    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert"><?= $escape($error) ?></div>
    <?php endif; ?>
    <?php if ($mensaje !== null): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status"><?= $escape($mensaje) ?></div>
    <?php endif; ?>

    <!-- Estado actual -->
    <section class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex items-start gap-4">
          <span class="relative mt-1 flex h-4 w-4">
            <?php if ($estado === 'open'): ?><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-[#82d115] opacity-60"></span><?php endif; ?>
            <span class="relative inline-flex h-4 w-4 rounded-full <?= $visual['punto'] ?>"></span>
          </span>
          <div>
            <h2 class="text-lg font-semibold"><?= $escape($visual['titulo']) ?></h2>
            <p class="mt-1 text-sm text-slate-500"><?= $escape($visual['texto']) ?></p>
            <?php if ($hayConfig): ?>
              <p class="mt-2 text-sm">
                <span class="rounded-full px-2 py-1 text-xs <?= $visual['chip'] ?>"><?= $escape($estadoEtiqueta) ?></span>
                <?php if (!empty($configuracion['numero_vinculado'])): ?>
                  <span class="ml-2 font-medium"><?= $escape(App\Services\TelefonoNormalizer::paraMostrar($configuracion['numero_vinculado'])) ?></span>
                <?php endif; ?>
              </p>
              <?php if ($configuracion['ultima_verificacion_en'] !== null): ?>
                <p class="mt-1 text-xs text-slate-400">Última comprobación: <?= $escape($configuracion['ultima_verificacion_en']) ?></p>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($accionPrimaria !== null): ?>
          <form method="post">
            <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="accion" value="<?= $escape($accionPrimaria[0]) ?>">
            <button type="submit" class="rounded-lg bg-acento px-5 py-2.5 text-sm font-medium text-white hover-acento">
              <?= $escape($accionPrimaria[1]) ?>
            </button>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($qr !== null): ?>
        <div class="mt-6 rounded-xl border border-[#0b6b38]/25 bg-[#0b6b38]/5 p-5">
          <h3 class="font-semibold text-[#0b6b38]">Paso 1 · Escanea este QR con el teléfono del número institucional</h3>
          <ol class="mt-2 list-decimal list-inside space-y-1 text-sm text-[#0b6b38]">
            <li>Abre WhatsApp en el teléfono.</li>
            <li>Menú (⋮) o Ajustes → <strong>Dispositivos vinculados</strong>.</li>
            <li><strong>Vincular un dispositivo</strong> y apunta la cámara a este código.</li>
          </ol>
          <div class="mt-4 flex flex-wrap items-center gap-6">
            <img src="<?= $escape($qr) ?>" alt="Código QR de vinculación de WhatsApp" class="h-56 w-56 rounded-lg border border-[#0b6b38]/25 bg-white p-2">
            <div class="space-y-2 text-sm">
              <p class="text-[#0b6b38]">El QR caduca en ~30 segundos; si se agota, genera uno nuevo.</p>
              <form method="post">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="accion" value="solicitar_qr">
                <button type="submit" class="rounded-lg border border-[#0b6b38]/35 bg-white px-4 py-2 text-sm hover:bg-[#dff3e7]">Generar QR nuevo</button>
              </form>
              <form method="post">
                <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="accion" value="consultar_estado">
                <button type="submit" class="rounded-lg bg-[#0b6b38] px-4 py-2 text-sm font-medium text-white hover:bg-[#095c30]">Ya lo escaneé · comprobar conexión</button>
              </form>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </section>

    <!-- ¿Cómo funciona? -->
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h2 class="font-semibold">¿Para qué sirve esta pantalla?</h2>
      <p class="mt-2 text-sm text-slate-600">
        AulaSender envía por WhatsApp a través de un programa intermediario llamado <em>Evolution API</em>,
        que corre en este mismo servidor. Su único trabajo es mantener la sesión del número institucional.
        Los mensajes salen siempre hacia el teléfono vinculado: nada llega a Evolution ni se almacena ahí.
      </p>
      <ol class="mt-3 space-y-2 text-sm text-slate-600">
        <li><strong>1. Vincular el número</strong> — aquí mismo, escaneando un QR una sola vez.</li>
        <li><strong>2. Crear campañas</strong> — en <a href="/campanas.php" class="underline">Campañas</a>, con filtros y variables.</li>
        <li><strong>3. Autorizar</strong> — un administrador confirma el envío; nada se manda sin ese paso.</li>
        <li><strong>4. El worker envía</strong> — un proceso en segundo plano manda los mensajes autorizados, uno por uno y con pausa entre ellos.</li>
      </ol>
    </section>

    <!-- Configuración (técnica) -->
    <details class="rounded-xl border border-slate-200 bg-white shadow-sm" <?= $hayConfig ? '' : 'open' ?>>
      <summary class="cursor-pointer px-5 py-4 font-semibold">Configuración de la conexión <?php if ($hayConfig): ?><span class="ml-2 text-xs font-normal text-slate-500">(normalmente no hay que tocar esto)</span><?php endif; ?></summary>
      <div class="border-t border-slate-100 p-5">
        <form method="post" class="grid gap-4 sm:grid-cols-2">
          <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
          <input type="hidden" name="accion" value="guardar">
          <fieldset class="sm:col-span-2">
            <legend class="text-sm font-medium">¿Dónde corre Evolution API?</legend>
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
              <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-300 p-3 text-sm has-[:checked]:border-slate-900 has-[:checked]:bg-slate-50">
                <input type="radio" name="modo" value="integrated" class="mt-0.5" <?= $valoresFormulario['modo'] === 'integrated' ? 'checked' : '' ?>>
                <span><strong>En este servidor (recomendado)</strong>
                <span class="block text-xs text-slate-500">Evolution corre como un contenedor Docker junto a AulaSender. Sin URL ni clave que escribir.</span></span>
              </label>
              <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-300 p-3 text-sm has-[:checked]:border-slate-900 has-[:checked]:bg-slate-50">
                <input type="radio" name="modo" value="external" class="mt-0.5" <?= $valoresFormulario['modo'] === 'external' ? 'checked' : '' ?>>
                <span><strong>En otro servidor</strong>
                <span class="block text-xs text-slate-500">Requiere la URL y la API Key de ese Evolution externo.</span></span>
              </label>
            </div>
          </fieldset>
          <label class="text-sm font-medium">Nombre de la instancia
            <input name="nombre_instancia" required maxlength="100" value="<?= $escape($valoresFormulario['nombre_instancia']) ?>" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
            <span class="mt-1 block text-xs font-normal text-slate-500">Identificador interno del número en Evolution. Si no lo conoces, deja «aulasender».</span>
          </label>
          <label class="text-sm font-medium">URL de Evolution externa
            <input name="url_api" type="url" maxlength="255" value="<?= $escape($valoresFormulario['url_api']) ?>" placeholder="https://evolution.ejemplo.edu" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
            <span class="mt-1 block text-xs font-normal text-slate-500">Solo aplica si elegiste «En otro servidor».</span>
          </label>
          <label class="text-sm font-medium sm:col-span-2">API Key de Evolution externa
            <input name="api_key" type="password" maxlength="512" autocomplete="new-password" value="" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 font-normal">
            <span class="mt-1 block text-xs font-normal text-slate-500">
              <?php if ($configuracion['api_key_configurada'] && $configuracion['modo'] === 'external'): ?>
                Ya hay una clave guardada; déjala vacía para conservarla. Se cifra y nunca se muestra de nuevo.
              <?php elseif ($configuracion['modo'] === 'integrated'): ?>
                No es necesaria con Evolution en este servidor: se usa la clave interna definida en el archivo .env del servidor.
              <?php else: ?>
                Escribe la API Key del Evolution externo (se cifra al guardar y no vuelve a mostrarse).
              <?php endif; ?>
            </span>
          </label>
          <div class="sm:col-span-2">
            <button type="submit" class="rounded-lg bg-acento px-4 py-2 text-sm font-medium text-white hover-acento">Guardar configuración</button>
          </div>
        </form>
      </div>
    </details>

    <!-- Acciones avanzadas -->
    <details class="rounded-xl border border-slate-200 bg-white shadow-sm">
      <summary class="cursor-pointer px-5 py-4 font-semibold">Acciones avanzadas</summary>
      <div class="space-y-3 border-t border-slate-100 p-5">
        <?php foreach ($accionesAvanzadas as [$accion, $titulo, $descripcion]): ?>
          <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-3">
            <div class="max-w-md text-sm">
              <div class="font-medium"><?= $escape($titulo) ?></div>
              <p class="text-xs text-slate-500"><?= $escape($descripcion) ?></p>
            </div>
            <form method="post" <?= $accion === 'cerrar_sesion' ? 'onsubmit="return confirm(\'¿Desvincular el número de WhatsApp? Para volver a enviar habrá que escanear el QR de nuevo.\')"' : '' ?>>
              <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">
              <input type="hidden" name="accion" value="<?= $escape($accion) ?>">
              <button type="submit" class="rounded-lg border px-4 py-2 text-sm <?= $accion === 'cerrar_sesion' ? 'border-red-300 text-red-700 hover:bg-red-50' : 'border-slate-300 hover:bg-slate-50' ?>">
                <?= $accion === 'cerrar_sesion' ? 'Desvincular…' : 'Ejecutar' ?>
              </button>
            </form>
          </div>
        <?php endforeach; ?>
        <p class="text-xs text-slate-500">La API Key se cifra al guardarse y nunca se devuelve al navegador.</p>
      </div>
    </details>
  </main>
</body>
</html>
