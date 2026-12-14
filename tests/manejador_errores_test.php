<?php

declare(strict_types=1);

/**
 * Prueba del manejador global de errores (A8).
 *
 * Corre subprocesos reales: uno en CLI y otro contra un servidor embebido con
 * docroot FUERA del repositorio, para no dejar archivos en el arbol.
 *
 * Lo que se exige no es "que salga algo", sino tres propiedades:
 *   1. el detalle tecnico NUNCA llega al cliente (puede traer tablas o datos),
 *   2. el log si lo recibe, con el codigo que los cruza,
 *   3. el codigo de salida en CLI sigue siendo distinto de cero, para que las
 *      demas suites del proyecto no den OK sobre un error.
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\Database;

function assertManejador(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

$marcador = 'SECRETO-NoDebeAparecer-' . bin2hex(random_bytes(3));
$docroot = sys_get_temp_dir() . '/as_probe_' . bin2hex(random_bytes(3));
$cli = sys_get_temp_dir() . '/as_probe_cli.php';
$bitacoraPrueba = sys_get_temp_dir() . '/as_probe_err.log';
$procesoServidor = null;

@mkdir($docroot, 0777, true);
$bootstrap = escapeshellarg(dirname(__DIR__) . '/config/bootstrap.php');

try {
    // ------------------------------------------------------------------
    // 1. CLI: excepcion no capturada
    // ------------------------------------------------------------------
    file_put_contents($cli, "<?php\nrequire {$bootstrap};\nthrow new RuntimeException('Fallo en tabla campana_destinatarios {$marcador}');\n");
    $salidaCli = [];
    $codigoCli = 0;
    exec('php -d error_log=' . escapeshellarg($bitacoraPrueba) . ' ' . escapeshellarg($cli) . ' 2>&1', $salidaCli, $codigoCli);
    $textoCli = implode("\n", $salidaCli);

    assertManejador($codigoCli !== 0, "CLI debe salir con codigo distinto de cero, salio $codigoCli. Salida: $textoCli");
    assertManejador($codigoCli === 255, "CLI debe conservar el codigo 255 de PHP, dio $codigoCli");
    assertManejador(preg_match('/codigo [0-9a-f]{8}/', $textoCli) === 1, 'CLI debe mostrar un codigo corto: ' . $textoCli);
    // En CLI el detalle es necesario (es el operador o la suite quien lee), y
    // muchas pruebas del proyecto buscan el mensaje en la salida.
    assertManejador(
        str_contains($textoCli, $marcador),
        'CLI SI debe mostrar el detalle para poder diagnosticar: ' . $textoCli
    );
    assertManejador(
        str_contains((string) @file_get_contents($bitacoraPrueba), $marcador),
        'El log SI debe recibir el detalle para poder diagnosticar'
    );

    // ------------------------------------------------------------------
    // 2. Web: mismo fallo, servido por un servidor real
    // ------------------------------------------------------------------
    file_put_contents($docroot . '/boom.php', "<?php\nrequire {$bootstrap};\nthrow new RuntimeException('Consulta a exclusiones telefono {$marcador}');\n");
    $puerto = 8765;
    $correr = static function (string $ruta) use ($docroot, $puerto): array {
        $logSrv = sys_get_temp_dir() . '/as_srv.log';
        $orden = sprintf(
            'php -S 127.0.0.1:%d -t %s > %s 2>&1 & echo $!',
            $puerto,
            escapeshellarg($docroot),
            escapeshellarg($logSrv)
        );
        $pid = (int) trim((string) shell_exec($orden));
        usleep(1800000);
        $ch = curl_init("http://127.0.0.1:$puerto/$ruta");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 25,
        ]);
        $respuesta = (string) curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $tam = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        shell_exec('kill -9 ' . $pid . ' 2>/dev/null');
        usleep(300000);
        return [
            'estado' => $estado,
            'cabeceras' => substr($respuesta, 0, $tam),
            'cuerpo' => substr($respuesta, $tam),
        ];
    };

    $web = $correr('boom.php');
    assertManejador($web['estado'] === 500, "La pagina debe responder 500, respondio {$web['estado']}");
    assertManejador(strlen($web['cuerpo']) > 200, 'El cuerpo no debe venir vacio: ' . strlen($web['cuerpo']));
    assertManejador(!str_contains($web['cuerpo'], $marcador), 'El HTML al navegador NO puede contener el detalle tecnico');
    assertManejador(!str_contains($web['cuerpo'], 'exclusiones'), 'El HTML no debe nombrar tablas');
    assertManejador(
        preg_match('/([0-9a-f]{8})/', strip_tags($web['cuerpo']), $mm) === 1,
        'El HTML debe mostrar un codigo de error: ' . substr($web['cuerpo'], 0, 260)
    );
    assertManejador(str_contains($web['cuerpo'], 'Ocurri'), 'El HTML debe dar un mensaje legible: ' . substr($web['cuerpo'], 0, 260));
    assertManejador(str_contains($web['cabeceras'], 'Content-Type: text/html'), 'Debe declarar el tipo de contenido');
    assertManejador(str_contains($web['cabeceras'], 'Cache-Control: no-store'), 'La pagina de error no debe cachearse');

    // Error con salida previa. Hay dos casos fisicamente distintos y se prueban
    // por separado, porque una vez que los bytes salieron no se pueden retractar:
    //   - salida pequena (dentro del buffer de 4096): debe quedar pagina limpia.
    //   - salida ya enviada: no se puede devolver 500 limpio, pero si garantizar
    //     que el aviso aparece y que no se filtra el detalle tecnico.
    file_put_contents($docroot . '/mitad.php', "<?php\nrequire {$bootstrap};\necho str_repeat('X', 200);\nthrow new RuntimeException('fallo en buffer {$marcador}');\n");
    file_put_contents($docroot . '/grande.php', "<?php\nrequire {$bootstrap};\necho str_repeat('Y', 9000);\nthrow new RuntimeException('fallo ya enviado {$marcador}');\n");

    $mitad = $correr('mitad.php');
    assertManejador(
        !str_contains($mitad['cuerpo'], str_repeat('X', 200)),
        'Un error antes del flush no debe devolver el HTML a medias'
    );
    assertManejador(
        str_contains($mitad['cuerpo'], 'Ocurri') && $mitad['estado'] === 500,
        "Debe verse la pantalla de error y el 500 (estado {$mitad['estado']})"
    );
    assertManejador(!str_contains($mitad['cuerpo'], $marcador), 'Ni siquiera a mitad se filtra el detalle');

    $grande = $correr('grande.php');
    assertManejador(str_contains($grande['cuerpo'], 'Ocurri'), 'Con salida ya enviada, al menos debe verse el aviso');
    assertManejador(!str_contains($grande['cuerpo'], $marcador), 'Con salida ya enviada tampoco se filtra el detalle');

    // ------------------------------------------------------------------
    // 3. Base de datos caida => 503 (distinto de un bug)
    // ------------------------------------------------------------------
    file_put_contents($docroot . '/dbcaida.php', "<?php\nrequire {$bootstrap};\nthrow new RuntimeException('No fue posible conectar con la base de datos.');\n");
    $db = $correr('dbcaida.php');
    assertManejador($db['estado'] === 503, "La caida de la base debe ser 503, fue {$db['estado']}");
    assertManejador(str_contains($db['cuerpo'], 'base de datos'), 'El 503 debe explicarse en lenguaje claro');
    // El detalle tecnico tampoco se filtra en este caso.
    assertManejador(!str_contains($db['cuerpo'], 'PDOException'), 'No debe filtrar nombres de clases');

    // ------------------------------------------------------------------
    // 4. Error fatal (no Throwable) => lo captura el shutdown handler
    // ------------------------------------------------------------------
    $cliFatal = sys_get_temp_dir() . '/as_probe_fatal.php';
    file_put_contents($cliFatal, "<?php\nrequire {$bootstrap};\ntrigger_error('revento por completo {$marcador}', E_USER_ERROR);\n");
    $salidaFatal = [];
    $codigoFatal = 0;
    exec('php -d error_log=' . escapeshellarg($bitacoraPrueba) . ' ' . escapeshellarg($cliFatal) . ' 2>&1', $salidaFatal, $codigoFatal);
    $textoFatal = implode("\n", $salidaFatal);
    assertManejador($codigoFatal !== 0, "Un fatal debe salir con codigo distinto de cero, salio $codigoFatal: $textoFatal");
    assertManejador(
        str_contains($textoFatal, 'Fatal') && str_contains($textoFatal, $marcador),
        'El shutdown handler debe reportar el fatal con su mensaje: ' . $textoFatal
    );
} finally {
    // Retirar servidores y archivos temporales aunque la prueba falle a mitad:
    // dejar un proceso escuchando en el puerto contamina la siguiente corrida.
    foreach ([$cli, $bitacoraPrueba] as $archivo) {
        @unlink($archivo);
    }
    if (isset($cliFatal) && is_string($cliFatal)) {
        @unlink($cliFatal);
    }
    foreach (['/boom.php', '/mitad.php', '/grande.php', '/dbcaida.php'] as $rel) {
        @unlink($docroot . $rel);
    }
    @rmdir($docroot);
    // La imagen no trae pkill: se busca por /proc.
    foreach (glob('/proc/[0-9]*') ?: [] as $proc) {
        $cmdline = @file_get_contents($proc . '/cmdline');
        if (is_string($cmdline) && str_contains($cmdline, '127.0.0.1:8765')) {
            exec('kill -9 ' . basename($proc) . ' 2>/dev/null');
        }
    }
}

fwrite(STDOUT, "OK: el manejador oculta el detalle, lo registra, da codigo visible, 503 si falta la base y conserva codigo de salida en CLI.\n");
