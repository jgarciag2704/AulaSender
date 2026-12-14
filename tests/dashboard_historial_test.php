<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Controllers\DashboardController;
use App\Controllers\HistorialController;
use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\Auditoria;
use App\Services\ColaEnvios;
use App\Services\Database;

function assertPanel(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = Database::connection();
$token = bin2hex(random_bytes(5));
$carrera = 'Dash ' . $token;
$contactoIds = [];
$campanaIds = [];
$usuarioId = null;

try {
    $usuarioId = Usuario::crear('Prueba Fase 6 ' . $token, 'fase6-' . $token . '@pruebas.local', bin2hex(random_bytes(10)), 'administrador');
    $fuente = FuenteContacto::idRegistroManual();

    $contactoIds[] = $c1 = Contacto::crear([
        'nombre' => 'Panel Uno ' . $token,
        'telefono_original' => '+5255' . random_int(10000000, 99999999),
        'telefono_normalizado' => '+52551' . random_int(100000000, 999999999),
        'matricula' => 'P-' . $token,
        'carrera' => $carrera,
        'periodo' => '2026',
    ], $fuente, $usuarioId);
    $contactoIds[] = $c2 = Contacto::crear([
        'nombre' => 'Panel Dos ' . $token,
        'telefono_original' => '+5255' . random_int(10000000, 99999999),
        'telefono_normalizado' => '+52552' . random_int(100000000, 999999999),
        'matricula' => 'P-' . $token,
        'carrera' => $carrera,
        'periodo' => '2026',
    ], $fuente, $usuarioId);

    $antes = CampanaDestinatario::metricasGlobales();
    $serieAntes = CampanaDestinatario::actividadDiaria();

    // Campaña con un enviado (hoy), uno fallido incierto y uno pendiente.
    $campanaIds[] = $ca = Campana::crear(Campana::validarDatos([
        'nombre' => 'Panel campaña ' . $token,
        'mensaje' => 'Hola {{nombre}}.',
        'filtro_carrera' => $carrera,
    ]), $usuarioId);
    Campana::preparar($ca);
    Campana::autorizar($ca, $usuarioId, null);
    $destinos = CampanaDestinatario::listar($ca, 'todos', 1)['destinatarios'];
    assertPanel(count($destinos) === 2, 'La campaña debe tener dos destinatarios.');
    ColaEnvios::marcarEnviado((int) $destinos[0]['id'], 'MSG-PANEL-' . $token);
    CampanaDestinatario::listar($ca, 'pendiente', 1); // (solo valida consulta)
    $pdo->prepare("UPDATE campana_destinatarios SET estado = 'fallido', incierto = 1, intentos = 1, ultimo_error = 'prueba' WHERE id = ?")
        ->execute([(int) $destinos[1]['id']]);

    $despues = CampanaDestinatario::metricasGlobales();
    assertPanel($despues['enviados'] - $antes['enviados'] === 1, 'Δ enviados debe reflejar el nuevo envío.');
    assertPanel($despues['inciertos'] - $antes['inciertos'] === 1, 'Δ inciertos debe contar el destino marcado.');
    assertPanel($despues['exito_porcentaje'] !== null, 'Debe calcular porcentaje de éxito.');

    $serie = CampanaDestinatario::actividadDiaria();
    $hoy = date('Y-m-d');
    assertPanel($serie[$hoy]['enviados'] > $serieAntes[$hoy]['enviados'], 'La serie diaria sube al enviar hoy.');
    assertPanel(count($serie) === 14, 'La serie debe cubrir 14 días (sin inventar huecos: ceros reales).');

    $resumenEstados = Campana::resumenEstados();
    assertPanel($resumenEstados['autorizada'] >= 1 && $resumenEstados['total'] >= 1, 'Conteo de campañas por estado.');

    $recientes = Campana::recientes(3);
    assertPanel(
        ($recientes[0]['id'] ?? null) == $ca && (int) $recientes[0]['enviados'] === 1,
        'La campaña reciente más actual debe traer su progreso.'
    );

    $resumenContactos = Contacto::resumen();
    assertPanel(
        $resumenContactos['total'] >= 2 && $resumenContactos['recientes'] >= 2,
        'El resumen de contactos cuenta los recientes.'
    );

    // ---- Historial con filtros ----
    $filtroCampana = CampanaDestinatario::listarHistorial(['campana_id' => $ca], null, null);
    assertPanel($filtroCampana['total'] === 2, 'Filtro por campaña devuelve ambos destinos.');

    $filtroEnviado = CampanaDestinatario::listarHistorial(['campana_id' => $ca, 'estado' => 'enviado'], null, null);
    assertPanel($filtroEnviado['total'] === 1, 'Filtro por estado enviado.');

    $filtroIncierto = CampanaDestinatario::listarHistorial(['campana_id' => $ca, 'estado' => 'incierto'], null, null);
    assertPanel($filtroIncierto['total'] === 1, 'El pseudo-estado incierto filtra fallidos no confirmados.');

    $filtroFecha = CampanaDestinatario::listarHistorial([
        'campana_id' => $ca,
        'desde' => date('Y-m-d'),
        'hasta' => date('Y-m-d'),
    ], null, null);
    assertPanel($filtroFecha['total'] === 1, 'El rango de fechas aplica a enviado_en.');

    $filtroFechaVacia = CampanaDestinatario::listarHistorial([
        'campana_id' => $ca,
        'desde' => date('Y-m-d', strtotime('-8 days')),
        'hasta' => date('Y-m-d', strtotime('-7 days')),
    ], null, null);
    assertPanel($filtroFechaVacia['total'] === 0, 'Rango sin actividad debe quedar vacío.');

    $filtroBuscar = CampanaDestinatario::listarHistorial(['buscar' => 'Panel Uno ' . $token], null, null);
    assertPanel($filtroBuscar['total'] === 1, 'Búsqueda por nombre de contacto.');

    $paginado = CampanaDestinatario::listarHistorial(['campana_id' => $ca], 2, 1);
    assertPanel(count($paginado['destinatarios']) === 1 && $paginado['total'] === 2, 'Paginación del historial.');

    // ---- CSV ----
    $canal = fopen('php://temp', 'wb');
    $filas = HistorialController::escribirCsv($canal, ['campana_id' => $ca]);
    rewind($canal);
    $csv = stream_get_contents($canal);
    fclose($canal);
    assertPanel($filas === 2, 'El export devuelve las dos filas de la campaña.');
    $lineas = array_values(array_filter(explode("\n", trim(str_replace("\u{FEFF}", '', $csv)))));
    assertPanel(str_starts_with($lineas[0], '"id","campana"') || str_contains($lineas[0], 'campana'), 'Cabecera CSV presente.');
    assertPanel(substr($csv, 0, 3) === "\xEF\xBB\xBF", 'Debe incluir BOM UTF-8 para Excel.');
    $datos = array_map('str_getcsv', array_slice($lineas, 1));
    $estados = array_column($datos, 4);
    sort($estados);
    assertPanel($estados === ['enviado', 'fallido'], 'Filas CSV con estados correctos.');

    // ---- Auditoría reciente ----
    Auditoria::registrar($usuarioId, 'historial_exportado', 'campana_destinatarios', null, ['prueba' => true]);
    $eventos = Auditoria::recientes(5);
    assertPanel(($eventos[0]['accion'] ?? '') === 'historial_exportado', 'Los eventos recientes salen ordenados.');

    // ---- Render de dashboard e historial con sesión simulada ----
    $_SESSION['usuario_id'] = $usuarioId;
    $_SESSION['usuario_rol'] = 'administrador';
    $_SESSION['usuario_nombre'] = 'Panel ' . $token;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $_POST = [];
    ob_start();
    (new DashboardController())->manejar();
    $html = (string) ob_get_clean();
    assertPanel(str_contains($html, 'Resumen operativo'), 'El dashboard renderiza.');
    assertPanel(str_contains($html, 'Panel campaña ' . $token), 'La campaña semilla aparece en recientes.');
    assertPanel(str_contains($html, 'Actividad de envíos'), 'La serie diaria renderiza.');

    $_GET = ['campana' => (string) $ca, 'estado' => 'enviado'];
    ob_start();
    (new HistorialController())->manejar();
    $html = (string) ob_get_clean();
    assertPanel(str_contains($html, 'Historial de envíos'), 'El historial renderiza.');
    assertPanel(str_contains($html, 'MSG-PANEL') || str_contains($html, 'Panel Dos'), 'La fila filtrada aparece en la tabla.');
    assertPanel(!str_contains($html, 'Panel Uno'), 'El filtro excluye al destino fallido.');
} finally {
    foreach ($campanaIds as $campanaId) {
        $stmt = $pdo->prepare('DELETE FROM campanas WHERE id = :id');
        $stmt->execute(['id' => $campanaId]);
    }
    foreach ($contactoIds as $contactoId) {
        $stmt = $pdo->prepare('DELETE FROM contactos WHERE id = :id');
        $stmt->execute(['id' => $contactoId]);
    }
    if ($usuarioId !== null) {
        $stmt = $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = :u');
        $stmt->execute(['u' => $usuarioId]);
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = :id');
        $stmt->execute(['id' => $usuarioId]);
    }
}

fwrite(STDOUT, "OK: métricas reales, serie diaria, filtros de historial, CSV y render del panel.\n");
