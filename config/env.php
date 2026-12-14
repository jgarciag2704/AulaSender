<?php

declare(strict_types=1);

/**
 * Carga variables de entorno desde .env a $_ENV / getenv().
 * Deliberadamente simple: sin dependencias de Composer de terceros
 * para algo tan básico. Si el proyecto crece, se puede sustituir por
 * vlucas/phpdotenv sin cambiar la interfaz env().
 */
function aulasender_load_env(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        // Sin este segundo guard, un .env montado pero sin permiso de lectura para
        // www-data hace que file() devuelva false y el foreach de abajo emita un
        // Warning en CADA peticion (display_errors esta off, asi que solo ensucia
        // storage/logs hasta llenar el disco). Compose ya inyecta las variables por
        // env_file:, así que salir aqui es inofensivo: no se pierde configuracion.
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        $value = trim($value, "\"'");

        if (getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    }
}

function env(string $key, mixed $default = null): mixed
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === null) {
        return $default;
    }
    return match (strtolower((string) $value)) {
        'true' => true,
        'false' => false,
        default => $value,
    };
}

aulasender_load_env(dirname(__DIR__) . '/.env');
