<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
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

// Respuesta en JSON si algo se escapa del controlador: quien llama es Evolution,
// no una persona, y un HTML de error no podria interpretarlo.
App\Services\ManejadorErrores::instalar('json');

(new App\Controllers\EvolutionWebhookController())->manejar();
