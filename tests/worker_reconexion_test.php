<?php

declare(strict_types=1);

/**
 * Regresion del worker ante caida de la base de datos.
 *
 * Reproduccion fiel de un reinicio de MySQL (mantenimiento, OOM, arranque del
 * host) con el worker corriendo en --loop. El singleton de Database no se
 * revalidaba: tras el corte, TODOS los intentos fallaban con 2006 sobre el mismo
 * handle muerto y las campanas autorizadas se atascaban indefinidamente sin mas
 * aviso que lineas de ERROR en el log.
 *
 * El test es autovalidado: sin la recuperacion falla, con ella pasa. Eso es lo
 * que lo convierte en regresion y no en coreografia.
 *
 * Corre solo contra la base AISLADA (aborta si no) y solo en Linux, porque usa
 * /proc para detectar y matar procesos huerfanos.
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\Database;

function assertWorkerA4(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDOUT, "SALTADO: esta prueba necesita /proc (Linux). En el despliegue corre dentro del contenedor.\n");
    exit(0);
}

$pdo = Database::connection();
$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: el esquema '{$esquema}' no es de pruebas; esta prueba mata conexiones y campanas.\n");
    exit(1);
}

$token = bin2hex(random_bytes(5));
$carrera = 'RC ' . $token;
$log = sys_get_temp_dir() . '/worker_a4_' . $token . '.log';
$contactoIds = [];
$campanaIds = [];
$usuarioId = null;
$proceso = null;

/** PIDs de procesos whose cmdline mentions send_worker. */
$workersVivos = static function (): array {
    $vivos = [];
    foreach (glob('/proc/[0-9]*') ?: [] as $proc) {
        $cmdline = @file_get_contents($proc . '/cmdline');
        if (is_string($cmdline) && str_contains($cmdline, 'send_worker')) {
            $vivos[] = (int) basename($proc);
        }
    }
    return $vivos;
};

/** Conexiones del esquema de pruebas, excluyendo la nuestra. */
$conexionesAjenas = static function (PDO $pdo, int $mia) use ($esquema): array {
    $ids = [];
    foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll() as $fila) {
        if ((int) $fila['Id'] === $mia || (string) ($fila['db'] ?? '') !== $esquema) {
            continue;
        }
        $ids[] = (int) $fila['Id'];
    }
    return $ids;
};

/** Mata un PID sin depender de ext-posix. */
$mataproceso = static function (int $pid): void {
    if (function_exists('posix_kill')) {
        posix_kill($pid, 9);
        return;
    }
    exec('kill -9 ' . $pid . ' 2>/dev/null');
};

try {
    $usuarioId = Usuario::crear(
        'Admin A4 ' . $token,
        'a4-' . $token . '@pruebas.invalid',
        bin2hex(random_bytes(12)),
        'administrador'
    );
    $fuente = FuenteContacto::idRegistroManual();

    $crearAutorizada = static function (string $nombre) use ($fuente, $usuarioId, $carrera, $token, &$contactoIds, &$campanaIds): int {
        for ($i = 1; $i <= 2; $i++) {
            $telefono = '+5255' . random_int(10000000, 99999999);
            $contactoIds[] = Contacto::crear([
                'nombre' => 'A4 ' . $i . ' ' . $token,
                'telefono_original' => $telefono,
                'telefono_normalizado' => $telefono,
                'matricula' => 'A4-' . $token,
                'carrera' => $carrera,
                'periodo' => '2026',
            ], $fuente, $usuarioId);
        }
        $id = Campana::crear(Campana::validarDatos([
            'nombre' => $nombre . ' ' . $token,
            'mensaje' => 'Hola {{nombre}} ({{periodo}}).',
            'filtro_carrera' => $carrera,
        ]), $usuarioId);
        $campanaIds[] = $id;
        Campana::preparar($id);
        Campana::autorizar($id, $usuarioId, null);
        return $id;
    };

    // No se admite ningun worker previo: uno huerfano procesaria la campana y la
    // prueba daria un OK vacio (así se detecto que esta prueba debia blindarse).
    $huerfanos = $workersVivos();
    assertWorkerA4($huerfanos === [], 'Quedaron workers huerfanos: ' . implode(',', $huerfanos));

    $mia = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    // Las conexiones huérfanas de corridas anteriores tambien contaminan.
    foreach ($conexionesAjenas($pdo, $mia) as $huerfana) {
        $pdo->exec('KILL ' . $huerfana);
    }
    sleep(1);
    $antes = $conexionesAjenas($pdo, $mia);

    // Forma array: con cadena, proc_open envuelve en sh -c y proc_terminate mata
    // el shell dejando el php huerfano.
    $proceso = proc_open(
        [
            'php', dirname(__DIR__) . '/workers/send_worker.php',
            '--loop', '--simular=ok', '--poll-ms=250', '--delay-segundos=0', '--abandono-segundos=20',
        ],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
        $pipes,
        dirname(__DIR__)
    );
    assertWorkerA4(is_resource($proceso), 'No se pudo iniciar el worker.');
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    sleep(3);

    $nuevas = array_values(array_diff($conexionesAjenas($pdo, $mia), $antes));
    assertWorkerA4(count($nuevas) === 1, 'La conexion del worker no se identifico con certeza: ' . json_encode($nuevas));
    $pdo->exec('KILL ' . $nuevas[0]);

    // Hay que probar que el corte LO AFECTO de verdad; si no, un eventual exito
    // seria vacio.
    $corteVisto = false;
    for ($i = 0; $i < 16 && !$corteVisto; $i++) {
        usleep(500000);
        $corteVisto = str_contains((string) @file_get_contents($log), 'ERROR:');
    }
    assertWorkerA4($corteVisto, 'El worker no perdio su conexion: la prueba no vale.');

    // Trabajo que nace DESPUES del corte.
    $campanaId = $crearAutorizada('A4 tras corte');
    $estado = '';
    $ciclos = 0;
    while ($ciclos < 60) {
        $estado = (string) (Campana::buscarPorId($campanaId)['estado'] ?? '');
        if ($estado === 'completada') {
            break;
        }
        usleep(500000);
        $ciclos++;
    }
    assertWorkerA4(
        $estado === 'completada',
        "El worker no se recupero tras caer la base (estado=$estado tras $ciclos ciclos)"
    );

    $conteos = CampanaDestinatario::conteos($campanaId);
    assertWorkerA4($conteos['enviado'] === 2, 'Debe haber enviado los 2 destinos tras recuperarse: ' . json_encode($conteos));

    $bitacora = (string) @file_get_contents($log);
    $posError = strpos($bitacora, 'ERROR:');
    $posEnvio = strpos($bitacora, 'enviado destino #');
    assertWorkerA4($posError !== false && $posEnvio !== false && $posEnvio > $posError, 'El orden del log debe ser error y despues reanudacion.');
} finally {
    if (is_resource($proceso)) {
        proc_terminate($proceso, 9);
        proc_close($proceso);
    }
    foreach ($workersVivos() as $pid) {
        $mataproceso($pid);
    }
    foreach ($campanaIds as $id) {
        $pdo->prepare('DELETE FROM campana_destinatarios WHERE campana_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM campanas WHERE id = ?')->execute([$id]);
    }
    foreach ($contactoIds as $id) {
        $pdo->prepare('DELETE FROM contactos WHERE id = ?')->execute([$id]);
    }
    if ($usuarioId !== null) {
        $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = ?')->execute([$usuarioId]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$usuarioId]);
    }
    @unlink($log);
}

fwrite(STDOUT, "OK: el worker sobrevive a la caida de MySQL y reanuda las campanas autorizadas.\n");
