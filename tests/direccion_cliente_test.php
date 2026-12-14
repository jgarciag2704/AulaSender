<?php

declare(strict_types=1);

/**
 * Prueba de DireccionCliente (IP real detras de proxy inverso).
 *
 * Es la pieza que hace util el limite de intentos (A6) en produccion: sin ella,
 * todos los usuarios comparten la IP del proxy y bloquear por IP castiga a toda la
 * institucion. Corre sin base de datos.
 */

require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\DireccionCliente;

function assertDir(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

/** Ejecuta una resolucion con un entorno dado. */
$probar = static function (?string $remota, ?string $xff, string $confiados): ?string {
    $_SERVER = [];
    if ($remota !== null) {
        $_SERVER['REMOTE_ADDR'] = $remota;
    }
    if ($xff !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
    if ($confiados === '') {
        putenv('TRUSTED_PROXY_CIDRS');
        unset($_ENV['TRUSTED_PROXY_CIDRS']);
    } else {
        putenv('TRUSTED_PROXY_CIDRS=' . $confiados);
        $_ENV['TRUSTED_PROXY_CIDRS'] = $confiados;
    }

    return DireccionCliente::resolver();
};

// ------------------------------------------------------------------
// 1. Sin proxy configurado (desarrollo): siempre REMOTE_ADDR
// ------------------------------------------------------------------
assertDir($probar('203.0.113.5', null, '') === '203.0.113.5', 'Sin proxy usa REMOTE_ADDR');
assertDir(
    $probar('192.168.1.9', '8.8.8.8', '') === '192.168.1.9',
    'Sin proxy configurado NO debe creer en X-Forwarded-For (o seria suplantable)'
);

// ------------------------------------------------------------------
// 2. Peer confiable: se toma la IP real del encabezado
// ------------------------------------------------------------------
assertDir(
    $probar('127.0.0.1', '203.0.113.77', '127.0.0.0/8') === '203.0.113.77',
    'Con proxy confiable debe devolver la IP del cliente'
);
// El salto mas a la derecha es el que escribio NUESTRO proxy: los de la izquierda
// los pudo inventar el cliente.
assertDir(
    $probar('127.0.0.1', '1.2.3.4, 203.0.113.99', '127.0.0.0/8') === '203.0.113.99',
    'Ignora las IPs falsas que el cliente anteponga en X-Forwarded-For'
);
assertDir(
    $probar('127.0.0.1', '203.0.113.10, 10.0.0.5', '127.0.0.0/8, 10.0.0.0/8') === '203.0.113.10',
    'Descarta saltos que tambien son proxies de confianza'
);

// ------------------------------------------------------------------
// 3. Peer NO confiable: se ignora el encabezado aunque exista
// ------------------------------------------------------------------
assertDir(
    $probar('198.51.100.4', '6.6.6.6', '127.0.0.0/8') === '198.51.100.4',
    'Un peer externo no puede hacerse pasar por proxy'
);

// ------------------------------------------------------------------
// 4. Valores basura y casos limite
// ------------------------------------------------------------------
assertDir($probar('127.0.0.1', '', '127.0.0.0/8') === '127.0.0.1', 'Encabezado vacio cae a REMOTE_ADDR');
assertDir($probar('127.0.0.1', 'no-es-una-ip', '127.0.0.0/8') === '127.0.0.1', 'Encabezado ilegible no rompe nada');
assertDir($probar(null, '203.0.113.1', '127.0.0.0/8') === null, 'Sin REMOTE_ADDR (CLI) devuelve null');
assertDir(
    $probar('127.0.0.1:5555', '203.0.113.21', '127.0.0.0/8') === '203.0.113.21',
    'Acepta el puerto pegado a la direccion'
);
assertDir($probar('127.0.0.1', '203.0.113.22, ', '127.0.0.0/8') === '203.0.113.22', 'Tolera comas colgantes');

// ------------------------------------------------------------------
// 5. CIDR IPv4 e IPv6
// ------------------------------------------------------------------
assertDir(
    $probar('10.1.2.3', '203.0.113.31', '10.0.0.0/8') === '203.0.113.31',
    'CIDR IPv4 debe reconocer una red /8'
);
assertDir(
    $probar('11.1.2.3', '203.0.113.32', '10.0.0.0/8') === '11.1.2.3',
    'Una IP fuera del CIDR no se confia'
);
assertDir(
    $probar('::1', '2001:db8::42', '::1/128') === '2001:db8::42',
    'CIDR IPv6 de host unico'
);
assertDir(
    $probar('fd00::abcd', '2001:db8::7', 'fd00::/8') === '2001:db8::7',
    'CIDR IPv6 de red'
);
assertDir(
    $probar('2001:db8::5', '9.9.9.9', 'fd00::/8') === '2001:db8::5',
    'IPv6 fuera de la red no se confia'
);

// ------------------------------------------------------------------
// 6. IP exacta sin mascara
// ------------------------------------------------------------------
assertDir($probar('172.18.0.2', '203.0.113.55', '172.18.0.2') === '203.0.113.55', 'Aceptar IP suelta sin /32');

// Orden estable: la resolucion no debe depender del orden de la lista de redes
assertDir(
    $probar('172.18.0.2', '203.0.113.56, 172.18.0.2', '172.18.0.2, 127.0.0.1') === '203.0.113.56',
    'Devuelve la ultima IP no confiada'
);

fwrite(STDOUT, "OK: ip real con proxy confiable, sin suplantacion por encabezado, IPv4/IPv6 y casos limite.\n");
