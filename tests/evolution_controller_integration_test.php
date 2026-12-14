<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Controllers\EvolutionController;
use App\Models\InstanciaWhatsapp;
use App\Services\Database;
use RuntimeException;

$testAppKey = base64_encode(random_bytes(32));
$_ENV['APP_KEY'] = $testAppKey;
putenv('APP_KEY=' . $testAppKey);

$pdo = Database::connection();
$admin = $pdo->query(
    "SELECT id, nombre FROM usuarios
     WHERE rol = 'administrador' AND activo = 1
     ORDER BY id LIMIT 1"
)->fetch();
if (!$admin) {
    throw new RuntimeException('La prueba requiere un administrador activo.');
}

$pdo->beginTransaction();
$_SESSION = [
    'usuario_id' => (int) $admin['id'],
    'usuario_rol' => 'administrador',
    'usuario_nombre' => (string) $admin['nombre'],
    '_csrf_token' => 'evolution-controller-test-token',
];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    '_csrf' => 'evolution-controller-test-token',
    'accion' => 'guardar',
    'modo' => 'integrated',
    'url_api' => '',
    'api_key' => '',
    'nombre_instancia' => 'aulasender-test',
];

register_shutdown_function(static function () use ($pdo): void {
    $settings = InstanciaWhatsapp::obtener();
    $configured = $settings !== null
        && $settings['modo'] === 'integrated'
        && $settings['url_api'] === env('EVOLUTION_INTERNAL_API_URL', 'http://aulasender_evolution:8080')
        && $settings['nombre_instancia'] === 'aulasender-test';
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (!$configured) {
        fwrite(STDERR, "Error: no se guardó la configuración integrada con URL externa vacía.\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: el modo integrado se guarda sin URL externa.\n");
});

(new EvolutionController())->manejar();

if ($pdo->inTransaction()) {
    $pdo->rollBack();
}
throw new RuntimeException('El controlador no completó el guardado de configuración.');
