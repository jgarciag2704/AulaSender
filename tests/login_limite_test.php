<?php

declare(strict_types=1);

/**
 * Prueba del limite de intentos de login (A6).
 *
 * Tiene que correr por HTTP: en CLI el limitador se omite deliberadamente (las
 * suites de integracion del proyecto llaman a Auth::intentarLogin() directo y su
 * contrato no debe cambiar). Un test de unidad aqui no probara nada.
 *
 * Aisla: crea su propio usuario y limpia la tabla al terminar. Requiere el
 * esquema de pruebas.
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Usuario;
use App\Services\Database;
use App\Services\LimiteIntentos;

function assertLogin(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

$pdo = Database::connection();
$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: esquema '{$esquema}' no es de pruebas. Esta prueba levanta un servidor y bloquea logins.\n");
    exit(1);
}

$uid = null;
$pid = null;
$puerto = 8771;

/** Llama a login.php y devuelve codigo + texto visible. */
$intentar = static function (string $email, string $password) use ($puerto): array {
    // Frasco de cookies NUEVO en cada llamada: login.php redirige al panel si ya
    // hay sesion iniciada, y compartir la cookie entre intentos invalidaria la
    // prueba (se descubro porque el vecino autenticado "secuestraba" lo que pasara
    // despues con el correo bloqueado).
    $frasco = sys_get_temp_dir() . '/a6c_' . bin2hex(random_bytes(4));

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
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $frasco, CURLOPT_COOKIEFILE => $frasco, CURLOPT_TIMEOUT => 20,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['email' => $email, 'password' => $password, '_csrf' => $tk]),
    ]);
    $r = (string) curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $tam = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $cuerpo = (string) substr($r, $tam);

    return [
        'codigo' => $codigo,
        'texto' => trim(preg_replace('/\s+/', ' ', strip_tags($cuerpo)) ?? ''),
        'frasco' => $frasco,
    ];
};

try {
    $pass = 'a6-' . bin2hex(random_bytes(8));
    $mail = 'a6-' . bin2hex(random_bytes(4)) . '@pruebas.invalid';
    $uid = Usuario::crear('Admin A6', $mail, $pass, 'administrador');

    // Levantar el servidor contra el MISMO esquema aislado.
    $orden = sprintf(
        'DB_DATABASE=%s php -S 127.0.0.1:%d -t %s > %s 2>&1 & echo $!',
        escapeshellarg($esquema),
        $puerto,
        escapeshellarg(dirname(__DIR__) . '/public'),
        escapeshellarg(sys_get_temp_dir() . '/a6_srv.log')
    );
    $pid = (int) trim((string) shell_exec($orden));
    usleep(2000000);

    // ------------------------------------------------------------------
    // 1. Los fallos se acumulan y el umbral se aplica ANTES de aceptar
    // ------------------------------------------------------------------
    $limite = LimiteIntentos::limites();
    for ($i = 1; $i <= $limite['par']; $i++) {
        $r = $intentar($mail, 'clave-muy-mala-' . $i);
        assertLogin(
            str_contains($r['texto'], 'Credenciales incorrectas'),
            "Intento $i deberia decir credenciales incorrectas, dijo: {$r['texto']}"
        );
        assertLogin($r['codigo'] === 200, "Intento $i no debe redirigir");
    }
    assertLogin(
        LimiteIntentos::contarFallos(null, $mail) === $limite['par'],
        'Deben quedar registrados los fallos: ' . LimiteIntentos::contarFallos(null, $mail)
    );

    // El siguiente intento, AUN CON LA CLAVE CORRECTA, debe rechazarse.
    $r = $intentar($mail, $pass);
    assertLogin(
        str_contains($r['texto'], 'Demasiados intentos fallidos'),
        'Debido bloquear aunque la clave sea correcta, dijo: ' . $r['texto']
    );
    assertLogin(str_contains($r['texto'], 'minuto'), 'Debe decir cuanto esperar: ' . $r['texto']);
    $auditoria = $pdo->query("SELECT COUNT(*) FROM auditoria WHERE accion = 'login_bloqueado'")->fetchColumn();
    assertLogin((int) $auditoria >= 1, 'El bloqueo debe quedar auditado');

    // Con la cookie de ESE intento bloqueado: no debe haber obtenido sesion.
    $chk = curl_init("http://127.0.0.1:$puerto/aspirantes.php");
    curl_setopt_array($chk, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $r['frasco'], CURLOPT_TIMEOUT => 20,
    ]);
    curl_exec($chk);
    $redirige = curl_getinfo($chk, CURLINFO_HTTP_CODE) === 302;
    curl_close($chk);
    @unlink($r['frasco']);
    assertLogin($redirige, 'Bloqueado no debe haber obtenido sesion');

    // ------------------------------------------------------------------
    // 2. No se evade cambiando mayusculas (colacion de usuarios.email)
    // ------------------------------------------------------------------
    $pdo->exec('DELETE FROM intentos_login');
    $mailMixto = strtoupper(substr($mail, 0, 4)) . substr($mail, 4);
    for ($i = 0; $i < $limite['par']; $i++) {
        $intentar($i % 2 === 0 ? $mail : $mailMixto, 'mala');
    }
    $r = $intentar($mail, $pass);
    assertLogin(
        str_contains($r['texto'], 'Demasiados intentos'),
        'Alternar mayusculas no debe duplicar el contador: ' . $r['texto']
    );

    // ------------------------------------------------------------------
    // 3. Se autodegrada: al pasar la ventana, vuelve a dejar entrar
    // ------------------------------------------------------------------
    $pdo->exec('UPDATE intentos_login SET ocurrido_en = CURRENT_TIMESTAMP - INTERVAL 60 MINUTE');
    $r = $intentar($mail, $pass);
    assertLogin(
        $r['codigo'] === 302,
        "Tras pasar la ventana debe dejar entrar de nuevo, HTTP {$r['codigo']} — {$r['texto']}"
    );
    assertLogin(
        LimiteIntentos::contarFallos(null, $mail) === 0,
        'El login correcto limpia los fallos del correo'
    );

    // ------------------------------------------------------------------
    // 4. La IP compartida no bloquea a los demas (umbral alto)
    // ------------------------------------------------------------------
    $pdo->exec('DELETE FROM intentos_login');
    $mailVecino = 'a6-vecino-' . bin2hex(random_bytes(3)) . '@pruebas.invalid';
    $passVecino = 'b-' . bin2hex(random_bytes(8));
    $uidVecino = Usuario::crear('Vecino A6', $mailVecino, $passVecino, 'operador');
    // Todos desde la misma IP (127.0.0.1), pero por debajo del umbral de IP.
    for ($i = 0; $i < $limite['par']; $i++) {
        $intentar($mail, 'mala');
    }
    $rVecino = $intentar($mailVecino, $passVecino);
    assertLogin(
        $rVecino['codigo'] === 302,
        'Un usuario distinto no debe pagarse con el bloqueo ajeno: ' . $rVecino['texto']
    );

    // ... y su propio correo si queda bloqueado
    $r = $intentar($mail, $pass);
    assertLogin(str_contains($r['texto'], 'Demasiados intentos'), 'Su propio correo si debe estar bloqueado');

    // ------------------------------------------------------------------
    // 5. Un correo inexistente tambien cuenta (no revela existencia)
    // ------------------------------------------------------------------
    $pdo->exec('DELETE FROM intentos_login');
    $fantasma = 'noexiste-' . bin2hex(random_bytes(4)) . '@pruebas.invalid';
    for ($i = 0; $i < $limite['par']; $i++) {
        $r = $intentar($fantasma, 'mala');
        assertLogin(str_contains($r['texto'], 'Credenciales incorrectas'), 'No debe revelar si el correo existe');
    }
    $r = $intentar($fantasma, 'mala');
    assertLogin(str_contains($r['texto'], 'Demasiados intentos'), 'El correo inexistente tambien se limita');
    assertLogin(
        (int) $pdo->query("SELECT COUNT(*) FROM auditoria WHERE accion='login_fallido' AND usuario_id IS NULL")->fetchColumn() >= $limite['par'],
        'Los fallos de correos inexistentes se auditaban sin usuario'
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
    $pdo->exec('DELETE FROM intentos_login');
    // Limpieza acotada: solo lo que esta prueba creo. Borrar por accion a secas
    // eliminaria auditoria legitima de otras corridas del mismo esquema.
    foreach (array_filter([$mail ?? null, $mailVecino ?? null, $fantasma ?? null]) as $correo) {
        $stmt = $pdo->prepare(
            "DELETE FROM auditoria
             WHERE accion IN ('login_fallido','login_bloqueado')
               AND JSON_UNQUOTE(JSON_EXTRACT(detalle, '\$.correo')) = ?"
        );
        $stmt->execute([LimiteIntentos::claveCorreo($correo)]);
    }
    foreach (array_filter([$uid ?? null, $uidVecino ?? null]) as $usuarioBorrar) {
        $pdo->prepare("DELETE FROM auditoria WHERE usuario_id = ? AND accion IN ('login','logout','login_fallido')")->execute([$usuarioBorrar]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$usuarioBorrar]);
    }
    @unlink(sys_get_temp_dir() . '/a6_srv.log');
    // Frascos de cookies sueltos de intentos posteriores.
    foreach (glob(sys_get_temp_dir() . '/a6c_*') ?: [] as $restos) {
        @unlink($restos);
    }
}

fwrite(STDOUT, "OK: bloqueo tras N fallos, no cede con clave correcta, sin evadir por mayusculas, autodegradable y sin castigar a los demas usuarios.\n");
