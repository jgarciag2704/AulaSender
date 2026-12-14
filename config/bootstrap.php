<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
} else {
    // Fallback sin Composer instalado: autoloader PSR-4 mínimo para App\.
    spl_autoload_register(function (string $class): void {
        $prefix = 'App\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $path = dirname(__DIR__) . '/app/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    });
}

date_default_timezone_set('America/Mexico_City');

// Instalado antes de iniciar la sesion: si algo falla al arrancar (incluido
// session_start), ya hay quien lo registre y muestre algo util.
\App\Services\ManejadorErrores::instalar();

// Antes de cualquier salida: las cabeceras deben ir en la respuesta, no en la vista.
\App\Services\CabecerasSeguras::aplicar();

\App\Services\Auth::iniciarSesionSegura();
