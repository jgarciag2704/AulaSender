<?php

declare(strict_types=1);

/**
 * Prueba de las cabeceras de seguridad HTTP (A7).
 *
 * Limitacion que hay que conocer: el Content-Security-Policy lo aplica el
 * NAVEGADOR, no el servidor. Desde aqui se comprueba que la cabecera viaja y que
 * cubre los recursos que el proyecto usa de verdad (origenes, data: del QR,
 * formularios). Que el navegador no bloquee nada se verifico enumerando el HTML:
 * un solo origen externo (el CDN), cero <base>/<object>/<iframe>, formularios sin
 * action externa y el QR como data: URI.
 *
 * Levanta su propio servidor embebido contra el MISMO esquema aislado. Solo Linux
 * (usa /proc para asegurar que no queda escuchando).
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Usuario;
use App\Services\Database;

function assertCabeceras(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDOUT, "SALTADO: necesita /proc para garantizar que no quedan servidores escuchando.\n");
    exit(0);
}

$pdo = Database::connection();
$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: esquema '{$esquema}' no es de pruebas.\n");
    exit(1);
}
// Autovalidacion: sin estas tablas el login falla y todo daria 302, lo que se
// leeria como un problema de cabeceras cuando es un esquema incompleto.
$faltantes = [];
foreach (['intentos_login', 'aspirantes', 'aspirante_carreras', 'aspirante_actividades', 'carreras'] as $tabla) {
    // PDO::query() no acepta parametros (eso es de prepare()); usarlo aqui tal
    // cual lanzaba un TypeError.
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$tabla]);
    if ((int) $stmt->fetchColumn() === 0) {
        $faltantes[] = $tabla;
    }
}
if ($faltantes !== []) {
    fwrite(STDERR, 'ABORTADO: faltan tablas: ' . implode(', ', $faltantes) . ". Aplique database/009-012.\n");
    exit(1);
}

$puerto = 8781;
$correo = 'cab@pruebas.invalid';
$clave = 'clave-larga-para-cab-1234';
$pid = null;
$frascos = [];

try {
    if (Usuario::buscarPorEmail($correo) === null) {
        Usuario::crear('Admin Cab', $correo, $clave, 'administrador');
    }
    // Fallos de corridas anteriores bloquearian el login de esta prueba.
    $pdo->exec('DELETE FROM intentos_login');

    $pid = (int) trim((string) shell_exec(sprintf(
        'php -S 127.0.0.1:%d -t %s > %s 2>&1 & echo $!',
        $puerto,
        escapeshellarg(dirname(__DIR__) . '/public'),
        escapeshellarg(sys_get_temp_dir() . '/cab_srv.log')
    )));
    usleep(2000000);

    $pedir = static function (string $ruta, string $frasco, bool $sesion = false) use ($puerto, $correo, $clave): array {
        if ($sesion) {
            $ch = curl_init("http://127.0.0.1:$puerto/login.php");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $frasco,
                CURLOPT_COOKIEFILE => $frasco, CURLOPT_TIMEOUT => 20,
            ]);
            $pagina = (string) curl_exec($ch);
            curl_close($ch);
            $tk = preg_match('/name="_csrf" value="([a-f0-9]+)"/', $pagina, $m) ? $m[1] : '';
            $ch = curl_init("http://127.0.0.1:$puerto/login.php");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $frasco, CURLOPT_COOKIEFILE => $frasco,
                CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
                CURLOPT_POSTFIELDS => http_build_query(['email' => $correo, 'password' => $clave, '_csrf' => $tk]),
            ]);
            curl_exec($ch);
            curl_close($ch);
        }
        $ch = curl_init("http://127.0.0.1:$puerto$ruta");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEFILE => $frasco, CURLOPT_COOKIEJAR => $frasco, CURLOPT_TIMEOUT => 20,
        ]);
        $respuesta = (string) curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $tam = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        return [
            'codigo' => $codigo,
            'cabeceras' => substr($respuesta, 0, $tam),
            'cuerpo' => substr($respuesta, $tam),
        ];
    };

    // ------------------------------------------------------------------
    // 1. Cabeceras presentes en la pagina publica
    // ------------------------------------------------------------------
    $nuevo = sys_get_temp_dir() . '/cab_' . bin2hex(random_bytes(3));
    $frascos[] = $nuevo;
    $r = $pedir('/login.php', $nuevo);
    assertCabeceras($r['codigo'] === 200, 'login debe responder 200: ' . $r['codigo']);
    foreach (
        [
        'X-Content-Type-Options: nosniff' => 'nosniff',
        'X-Frame-Options: DENY' => 'X-Frame-Options',
        'Referrer-Policy: same-origin' => 'Referrer-Policy',
        'Permissions-Policy' => 'Permissions-Policy',
        'Content-Security-Policy' => 'CSP',
        ] as $cabecera => $etiqueta
    ) {
        assertCabeceras(str_contains($r['cabeceras'], $cabecera), "falta la cabecera $etiqueta");
    }

    $csp = '';
    if (preg_match('/^Content-Security-Policy:\s*(.+)$/mi', $r['cabeceras'], $m)) {
        $csp = trim($m[1]);
    }
    assertCabeceras(str_contains($csp, "default-src 'self'"), 'CSP debe limitar a self: ' . $csp);
    assertCabeceras(str_contains($csp, "img-src 'self' data:"), 'CSP debe permitir el QR en data:');
    assertCabeceras(str_contains($csp, "form-action 'self'"), 'CSP debe restringir destinos de formulario');
    assertCabeceras(str_contains($csp, "frame-ancestors 'none'"), 'CSP debe impedir ser enmarcado');
    assertCabeceras(str_contains($csp, "base-uri 'none'"), 'CSP debe bloquear <base>');
    assertCabeceras(
        str_contains($csp, 'https://cdn.tailwindcss.com'),
        'CSP debe permitir el unico origen externo que usa el proyecto'
    );
    // Sobre HTTP no debe enviarse HSTS: podria bloquear el acceso si falla un cert.
    assertCabeceras(
        !str_contains($r['cabeceras'], 'Strict-Transport-Security'),
        'No debe enviarse HSTS por HTTP'
    );

    // ------------------------------------------------------------------
    // 2. Todas las pantallas autenticadas
    // ------------------------------------------------------------------
    $paginas = [
        '/dashboard.php', '/aspirantes.php', '/aspirante_nuevo.php', '/contactos.php',
        '/campanas.php', '/historial.php', '/importaciones.php', '/ajustes.php', '/evolution.php',
    ];
    foreach ($paginas as $ruta) {
        $frasco = sys_get_temp_dir() . '/cab_' . bin2hex(random_bytes(3));
        $frascos[] = $frasco;
        $x = $pedir($ruta, $frasco, true);
        assertCabeceras(
            $x['codigo'] === 200 && str_contains($x['cabeceras'], 'Content-Security-Policy'),
            "$ruta debe responder 200 con CSP (HTTP {$x['codigo']})"
        );
        assertCabeceras(strlen($x['cuerpo']) > 500, "$ruta debe devolver contenido real");
    }

    // ------------------------------------------------------------------
    // 3. La pagina de error tambien lleva cabeceras y no queda en blanco
    //    (es el incidente que provoco este trabajo)
    // ------------------------------------------------------------------
    $orden = ['aspirante_actividades', 'aspirante_carreras', 'aspirantes'];
    $ddls = [];
    foreach ($orden as $tabla) {
        $fila = $pdo->query('SHOW CREATE TABLE ' . $tabla)->fetch();
        $ddl = (string) ($fila['Create Table'] ?? '');
        assertCabeceras($ddl !== '', "no se pudo leer el DDL de $tabla");
        $ddls[$tabla] = $ddl;
    }
    $frascoErr = sys_get_temp_dir() . '/cab_' . bin2hex(random_bytes(3));
    $frascos[] = $frascoErr;
    $pedir('/aspirantes.php', $frascoErr, true);

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec('DROP TABLE IF EXISTS aspirante_actividades, aspirante_carreras, aspirantes');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $e = $pedir('/aspirantes.php', $frascoErr);
    // Se restaura antes de evaluar: si faltara una de las tres, las demas pruebas
    // del esquema fallarían por culpa de esta.
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_reverse($orden) as $tabla) {
        $pdo->exec($ddls[$tabla]);
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

    assertCabeceras($e['codigo'] === 500, 'La falta de tabla debe dar 500, dio ' . $e['codigo']);
    assertCabeceras(str_contains($e['cabeceras'], 'Content-Security-Policy'), 'El 500 debe conservar el CSP');
    assertCabeceras(str_contains($e['cabeceras'], 'nosniff'), 'El 500 debe conservar nosniff');
    assertCabeceras(str_contains($e['cuerpo'], 'Ocurri'), 'El 500 no debe ser una pagina en blanco');
    assertCabeceras(
        (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE()
               AND table_name IN ('aspirantes','aspirante_carreras','aspirante_actividades')"
        )->fetchColumn() === 3,
        'Las tres tablas deben quedar restauradas'
    );
} finally {
    if ($pid) {
        shell_exec('kill -9 ' . $pid . ' 2>/dev/null');
    }
    foreach (glob('/proc/[0-9]*') ?: [] as $proc) {
        $cmdline = @file_get_contents($proc . '/cmdline');
        if (is_string($cmdline) && str_contains($cmdline, '127.0.0.1:' . $puerto)) {
            shell_exec('kill -9 ' . basename($proc) . ' 2>/dev/null');
        }
    }
    foreach ($frascos as $frasco) {
        @unlink($frasco);
    }
    @unlink(sys_get_temp_dir() . '/cab_srv.log');
    if (isset($pdo) && $pdo instanceof PDO) {
        $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE email = ?');
        $stmt->execute(['cab@pruebas.invalid']);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $idUsuario) {
            $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = ?')->execute([(int) $idUsuario]);
            $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([(int) $idUsuario]);
        }
        $pdo->exec('DELETE FROM intentos_login');
    }
}

fwrite(STDOUT, "OK: cabeceras presentes en todas las pantallas, CSP coherente con los recursos reales y 500 legible con cabeceras.\n");
