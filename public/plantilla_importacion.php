<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Middleware\RequiereAutenticacion;

RequiereAutenticacion::manejar();

// Ruta fija del repositorio; no acepta parámetros del usuario.
$ruta = dirname(__DIR__) . '/ejemplos/importacion_contactos.csv';
if (!is_file($ruta)) {
    http_response_code(404);
    exit('La plantilla de ejemplo no está disponible.');
}

// BOM UTF-8 para que Excel abra los acentos correctamente al hacer doble clic.
// Se saca el buffer de la peticion: es una descarga, no debe duplicarse en RAM.
App\Services\ManejadorErrores::desactivarBuffer();

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="plantilla_contactos.csv"');
header('Content-Length: ' . (string) (filesize($ruta) + 3));
header('Cache-Control: no-store, private');
echo "\u{FEFF}";
readfile($ruta);
