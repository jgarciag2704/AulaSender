<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Cabeceras de seguridad HTTP (A7).
 *
 * Se ponen desde PHP y no desde nginx por dos razones practicas: el proyecto
 * sirve todo por public/*.php (no hay estaticos que proteger) y una Politica de
 * Seguridad de Contenido que depende del HTML de las vistas debe poder revisarse
 * junto a ese HTML.
 *
 * Lo que NO pretendemos: el CSP incluye 'unsafe-inline' en script-src porque las
 * vistas usan onclick/onsubmit en linea desde la Fase 1. Con esa clausula abierta
 * el CSP no mitiga un XSS inyectado; si mitiga navegaciones a formularios
 * externos, marcos, objetos, base-uri y origenes ajenos. Eliminar
 * 'unsafe-inline' exige migrar esos manejadores a eventos con nonce: queda
 * apuntado como deuda, no como tarea resuelta.
 *
 * img-src permite data: porque el codigo QR de WhatsApp llega como
 * data:image/png;base64 desde Evolution (Views/evolution/index.php); sin esa
 * clausula, la pantalla de vinculacion dejaria de mostrar el QR.
 */
final class CabecerasSeguras
{
    public static function aplicar(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        // El CDN de Tailwind es el unico origen externo del proyecto. Si algun dia
        // se autohospeda, basta con quitarlo de script-src y style-src.
        $cdn = 'https://cdn.tailwindcss.com';

        header("X-Content-Type-Options: nosniff");
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header("Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=()");
        header(
            "Content-Security-Policy: default-src 'self'; "
            . "script-src 'self' {$cdn} 'unsafe-inline'; "
            . "style-src 'self' {$cdn} 'unsafe-inline'; "
            . "img-src 'self' data:; "
            . "font-src 'self'; "
            . "connect-src 'self'; "
            . "form-action 'self'; "
            . "frame-ancestors 'none'; "
            . "base-uri 'none'; "
            . "object-src 'none'"
        );

        // HSTS solo tiene sentido (y solo es seguro enviarlo) sobre TLS: mandarlo
        // por HTTP podria bloquear el acceso si el certificado falla.
        $esHttps = (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        if ($esHttps) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}
