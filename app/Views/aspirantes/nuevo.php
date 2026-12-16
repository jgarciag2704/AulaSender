<?php

declare(strict_types=1);

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$marcadas = array_map('intval', (array) ($valores['carreras'] ?? []));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UDL AulaSender — Registrar aspirante</title>
<link rel="icon" href="/img/udl-logo.png" type="image/png">
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800">
  <?php require dirname(__DIR__) . '/layouts/nav.php'; ?>

  <main class="mx-auto max-w-xl space-y-5 px-4 py-6 sm:py-8">
    <?php if ($otro ?? false): ?>
      <div class="rounded-lg border border-[#0b6b38]/25 bg-[#eaf7ee] px-4 py-3 text-sm text-[#0b6b38]" role="status">
        ✔ Guardado. Captura al siguiente aspirante.
      </div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
        <?= $escape($error) ?>
        <?php if ($duplicados['mismos'] !== []): ?>
          <ul class="mt-2 list-inside list-disc">
            <?php foreach ($duplicados['mismos'] as $duplicado): ?>
              <li>
                <a class="underline font-medium" href="/aspirante.php?id=<?= (int) $duplicado['id'] ?>">
                  #<?= $escape($duplicado['id']) ?> · <?= $escape($duplicado['nombre']) ?>
                </a>
                <span class="text-xs">(<?= $escape($duplicado['telefono_original']) ?>, alta <?= $escape(substr((string) $duplicado['creado_en'], 0, 16)) ?>)</span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
      <h1 class="text-lg font-semibold">Registrar aspirante</h1>
      <p class="mt-1 text-sm text-slate-500">
        Los tres campos del formato en papel. Se guarda quién y cuándo lo registró.
      </p>

      <form method="post" class="mt-4 space-y-4">
        <input type="hidden" name="_csrf" value="<?= $escape($csrf) ?>">

        <label class="block text-sm font-medium">Nombre *
          <input name="nombre" required maxlength="150" autofocus autocomplete="off"
                 value="<?= $escape($valores['nombre']) ?>"
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5 font-normal">
        </label>

        <label class="block text-sm font-medium">Escuela de procedencia
          <input name="escuela_procedencia" maxlength="150" autocomplete="off"
                 value="<?= $escape($valores['escuela_procedencia']) ?>"
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5 font-normal">
        </label>

        <label class="block text-sm font-medium">Teléfono *
          <input name="telefono_original" required maxlength="64" type="tel" inputmode="tel" autocomplete="off"
                 value="<?= $escape($valores['telefono_original']) ?>" placeholder="55 1234 5678 o +52..."
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5 font-normal">
          <span class="mt-1 block text-xs font-normal text-slate-500">
            Espacios, paréntesis o guiones no importan; se guarda en formato internacional.
          </span>
        </label>

        <fieldset class="rounded-lg border border-slate-200 p-4">
          <legend class="px-1 text-sm font-medium">Carreras de interés</legend>
          <p class="text-xs text-slate-500">Puede marcar varias. Ninguna es obligatoria.</p>
          <div class="mt-3 grid gap-2 sm:grid-cols-2">
            <?php foreach ($carreras as $carrera): $id = (int) $carrera['id']; ?>
              <label class="flex items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-slate-900 has-[:checked]:bg-slate-50">
                <input type="checkbox" name="carreras[]" value="<?= $id ?>"
                       class="mt-0.5 rounded border-slate-300" <?= in_array($id, $marcadas, true) ? 'checked' : '' ?>>
                <span><?= $escape($carrera['nombre']) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <label class="block text-sm font-medium">Próxima acción (opcional)
          <input type="date" name="proxima_accion" value="<?= $escape($valores['proxima_accion']) ?>"
                 class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2.5 font-normal">
          <span class="mt-1 block text-xs font-normal text-slate-500">
            Si la dejas, aparecerá en «Pendientes de hoy» del listado. No se envía ningún aviso.
          </span>
        </label>

        <?php if ($duplicados['mismo_telefono'] !== [] && $duplicados['mismos'] === []): ?>
          <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-700">
            Ya hay aspirantes con este teléfono (p. ej. familias). Puedes guardar sin problema;
            quedará anotado en el historial.
            <?php foreach ($duplicados['mismo_telefono'] as $comparte): ?>
              <a class="underline" href="/aspirante.php?id=<?= (int) $comparte['id'] ?>">#<?= $escape($comparte['id']) ?></a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($duplicados['mismos'] !== []): ?>
          <label class="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <input type="checkbox" name="confirmar_duplicado" value="1" class="mt-0.5 rounded border-slate-300">
            <span>Revisé los registros de arriba y <strong>es otra persona</strong> (o quiero guardarla otra vez).</span>
          </label>
        <?php endif; ?>

        <div class="flex flex-wrap gap-2 border-t border-slate-100 pt-4">
          <button type="submit" class="rounded-lg bg-acento px-5 py-2.5 text-sm font-medium text-white hover-acento">
            Guardar aspirante
          </button>
          <button type="submit" name="otro_mismo" value="1"
                  class="rounded-lg border border-slate-300 bg-white px-5 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
            Guardar y capturar otro
          </button>
          <a href="/aspirantes.php" class="rounded-lg px-4 py-2.5 text-sm text-slate-500 hover:text-slate-800">Cancelar</a>
        </div>
      </form>
    </section>

    <p class="text-xs text-slate-500">
      Guardar un aspirante <strong>no</strong> lo agrega a contactos ni a ninguna campaña, y
      <strong>no</strong> lo autoriza a recibir WhatsApp: la autorización se registra aparte, en su ficha.
    </p>
  </main>
</body>
</html>
