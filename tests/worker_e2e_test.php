<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\Database;

function assertWorker(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Código de salida del worker CLI con los argumentos dados. */
function codigoWorker(string $args): int
{
    $script = escapeshellarg(dirname(__DIR__) . '/workers/send_worker.php');
    $fin = sys_get_temp_dir() . '/wk_' . bin2hex(random_bytes(4)) . '.out';
    shell_exec('php ' . $script . ' ' . $args . ' > ' . escapeshellarg($fin) . ' 2>&1; echo $? >> ' . escapeshellarg($fin));
    $lineas = file($fin) ?: [];
    unlink($fin);
    return (int) trim((string) end($lineas));
}

$pdo = Database::connection();
$token = bin2hex(random_bytes(5));
$carrera = 'WK ' . $token;
$contactoIds = [];
$campanaIds = [];
$usuarioId = null;

try {
    $usuarioId = Usuario::crear('Prueba Worker ' . $token, 'worker-' . $token . '@pruebas.local', bin2hex(random_bytes(12)), 'administrador');
    $fuente = FuenteContacto::idRegistroManual();
    for ($i = 1; $i <= 2; $i++) {
        $telefono = '+5255' . random_int(10000000, 99999999);
        $contactoIds[] = Contacto::crear([
            'nombre' => 'Worker ' . $i . ' ' . $token,
            'telefono_original' => $telefono,
            'telefono_normalizado' => $telefono,
            'matricula' => 'W-' . $token,
            'carrera' => $carrera,
            'periodo' => '2026',
        ], $fuente, $usuarioId);
    }

    $crearAutorizada = function (string $nombre) use ($carrera, $token, $usuarioId): int {
        $id = Campana::crear(Campana::validarDatos([
            'nombre' => $nombre . ' ' . $token,
            'mensaje' => 'Hola {{nombre}} ({{periodo}}).',
            'filtro_carrera' => $carrera,
        ]), $usuarioId);
        Campana::preparar($id);
        Campana::autorizar($id, $usuarioId, null);
        return $id;
    };

    // --- 1) Simulación ok: todo enviado y campaña completada ---
    $campanaIds[] = $cOk = $crearAutorizada('WK ok');
    assertWorker(codigoWorker("--simular=ok --campana={$cOk} --delay-segundos=0 --poll-ms=100") === 0, 'Ejecución simulada debe terminar en 0.');
    $conteos = CampanaDestinatario::conteos($cOk);
    assertWorker($conteos['enviado'] === 2 && $conteos['pendiente'] === 0, 'El worker debe enviar los dos destinos.');
    $campana = Campana::buscarPorId($cOk);
    assertWorker($campana['estado'] === 'completada' && $campana['finalizada_en'] !== null, 'La campaña se marca completada.');

    // --- 2) Simulación crash: reclamado sin resultado → recuperación incierta ---
    $campanaIds[] = $cCrash = $crearAutorizada('WK crash');
    $codigo = codigoWorker("--simular=crash --campana={$cCrash} --delay-segundos=0 --poll-ms=100");
    assertWorker($codigo === 70, 'La simulación de corte termina con código 70 (salida ' . $codigo . ').');
    $pdo->prepare('UPDATE campana_destinatarios SET bloqueado_en = CURRENT_TIMESTAMP - INTERVAL 10 MINUTE WHERE campana_id = ?')
        ->execute([$cCrash]);
    codigoWorker("--simular=ok --campana={$cCrash} --delay-segundos=0 --poll-ms=100 --abandono-segundos=60");
    $conteos = CampanaDestinatario::conteos($cCrash);
    assertWorker(
        $conteos['enviado'] === 1 && $conteos['incierto'] === 1 && $conteos['en_proceso'] === 0,
        'El destino abandonado queda incierto y no se reenvía; el restante se envía.'
    );
    assertWorker(Campana::buscarPorId($cCrash)['estado'] === 'completada', 'La campaña con inciertos también se cierra.');

    // --- 3) Simulación fallo permanente ---
    $campanaIds[] = $cFail = $crearAutorizada('WK perm');
    codigoWorker("--simular=permanente --campana={$cFail} --delay-segundos=0 --poll-ms=100");
    $conteos = CampanaDestinatario::conteos($cFail);
    assertWorker($conteos['fallido'] === 2 && $conteos['incierto'] === 0, 'Un 400 marca fallido permanente, no incierto.');

    // --- 4) Simulación reintentable con max-reintentos=1 ---
    $campanaIds[] = $cRetry = $crearAutorizada('WK retry');
    codigoWorker("--simular=reintentable --campana={$cRetry} --delay-segundos=0 --poll-ms=100 --max-reintentos=1");
    $destinos = CampanaDestinatario::listar($cRetry, 'fallido', 1)['destinatarios'];
    assertWorker(count($destinos) === 2, 'Agotado el máximo, todo queda fallido.');
    assertWorker((int) $destinos[0]['intentos'] === 1, 'Un solo intento registrado con max=1.');

    // --- 5) Reintento reintentable con backoff caducado dentro del mismo lote ---
    $campanaIds[] = $cBack = $crearAutorizada('WK back');
    codigoWorker("--simular=reintentable --campana={$cBack} --delay-segundos=0 --poll-ms=100 --max-reintentos=3 --lote=1");
    $destinos = CampanaDestinatario::listar($cBack, 'pendiente', 1)['destinatarios'];
    assertWorker(count($destinos) === 2, 'Con lote=1 y max=3, el destino fallido vuelve a pendiente con el otro intacto.');
    $pdo->prepare("UPDATE campana_destinatarios SET bloqueado_hasta = CURRENT_TIMESTAMP - INTERVAL 1 MINUTE, intentos = 3 WHERE campana_id = ? AND estado = 'pendiente'")
        ->execute([$cBack]);
    codigoWorker("--simular=reintentable --campana={$cBack} --delay-segundos=0 --poll-ms=100 --max-reintentos=3");
    $conteos = CampanaDestinatario::conteos($cBack);
    assertWorker($conteos['fallido'] === 2 && $conteos['incierto'] === 0, 'Agotados los intentos reintentables quedan fallidos normales.');

    // --- 6) Ejecución sobre campaña completada no reclama nada ---
    assertWorker(codigoWorker("--simular=ok --campana={$cOk} --delay-segundos=0 --poll-ms=100") === 0, 'Salida normal sin trabajo pendiente.');

    $lista = implode(',', array_map('intval', $campanaIds));
    $eventos = $pdo->query("SELECT accion FROM auditoria WHERE entidad = 'campanas' AND entidad_id IN ({$lista}) AND usuario_id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    assertWorker(in_array('campana_completada', $eventos, true), 'El worker registra campana_completada en auditoría.');
} finally {
    foreach ($campanaIds as $campanaId) {
        $stmt = $pdo->prepare('DELETE FROM campanas WHERE id = :id');
        $stmt->execute(['id' => $campanaId]);
    }
    if ($campanaIds !== []) {
        $lista = implode(',', array_map('intval', $campanaIds));
        $pdo->exec("DELETE FROM auditoria WHERE entidad = 'campanas' AND entidad_id IN ({$lista})");
    }
    foreach ($contactoIds as $contactoId) {
        $stmt = $pdo->prepare('DELETE FROM contactos WHERE id = :id');
        $stmt->execute(['id' => $contactoId]);
    }
    if ($usuarioId !== null) {
        $stmt = $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = :u');
        $stmt->execute(['u' => $usuarioId]);
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = :id');
        $stmt->execute(['id' => $usuarioId]);
    }
}

fwrite(STDOUT, "OK: worker CLI con simulación ok, corte/recuperación, permanente, reintentos y cierre de campañas.\n");
