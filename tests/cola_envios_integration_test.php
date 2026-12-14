<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\ColaEnvios;
use App\Services\Database;
use App\Services\EnvioFalloException;

function assertCola(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = Database::connection();
$token = bin2hex(random_bytes(6));
$carrera = 'Cola ' . $token;
$contactoIds = [];
$campanaIds = [];
$usuarioId = null;
$pdo2 = null;

function destinoEstado(PDO $pdo, int $campanaId, string $telefono): array
{
    $stmt = $pdo->prepare('SELECT * FROM campana_destinatarios WHERE campana_id = ? AND telefono_normalizado = ?');
    $stmt->execute([$campanaId, $telefono]);
    return $stmt->fetch() ?: [];
}

try {
    $usuarioId = Usuario::crear('Prueba Fase 5 ' . $token, 'fase5-' . $token . '@pruebas.local', bin2hex(random_bytes(12)), 'administrador');
    $fuente = FuenteContacto::idRegistroManual();
    $telefonos = [];
    for ($i = 1; $i <= 3; $i++) {
        $telefono = '+5255' . random_int(10000000, 99999999);
        $telefonos[$i] = $telefono;
        $contactoIds[] = Contacto::crear([
            'nombre' => 'Cola Prueba ' . $i . ' ' . $token,
            'telefono_original' => $telefono,
            'telefono_normalizado' => $telefono,
            'matricula' => 'C-' . $token . '-' . $i,
            'carrera' => $carrera,
            'periodo' => '2026',
        ], $fuente, $usuarioId);
    }

    // ---- Campaña C1: flujo completo de reclamos y resultados ----
    $campanaIds[] = $c1 = Campana::crear(Campana::validarDatos([
        'nombre' => 'Cola C1 ' . $token,
        'mensaje' => 'Hola {{nombre}}.',
        'filtro_carrera' => $carrera,
    ]), $usuarioId);
    Campana::preparar($c1);
    Campana::autorizar($c1, $usuarioId, null);

    $a = ColaEnvios::reclamar('worker-prueba', $c1);
    assertCola($a !== null, 'Debe reclamar el primer destino.');
    assertCola((int) $a['intentos'] === 1, 'El reclamo cuenta el intento.');
    $filaA = destinoEstado($pdo, $c1, $a['telefono_normalizado']);
    assertCola($filaA['estado'] === 'en_proceso' && $filaA['bloqueado_por'] === 'worker-prueba', 'El destino queda bloqueado.');
    $c1Db = Campana::buscarPorId($c1);
    assertCola($c1Db['estado'] === 'en_envio' && $c1Db['iniciada_en'] !== null, 'La campaña arranca en_envio al primer reclamo.');

    $b = ColaEnvios::reclamar('worker-prueba', $c1);
    assertCola($b !== null && $b['id'] !== $a['id'], 'Cada reclamo entrega un destino distinto.');
    $c = ColaEnvios::reclamar('otro-worker', $c1);
    assertCola($c !== null && !in_array($c['id'], [$a['id'], $b['id']], true), 'Debe quedar un tercer destino.');
    assertCola(ColaEnvios::reclamar('worker-prueba', $c1) === null, 'Sin pendientes el reclamo devuelve null.');

    ColaEnvios::marcarEnviado((int) $a['id'], 'MSG-' . $token);
    $filaA = destinoEstado($pdo, $c1, $a['telefono_normalizado']);
    assertCola(
        $filaA['estado'] === 'enviado'
            && $filaA['evolution_message_id'] === 'MSG-' . $token
            && $filaA['enviado_en'] !== null
            && $filaA['bloqueado_por'] === null,
        'marcarEnviado libera el bloqueo y registra el id del proveedor.'
    );

    // Reintentable: vuelve a pendiente con respaldo; no se reclama antes de tiempo.
    ColaEnvios::marcarFallo((int) $b['id'], EnvioFalloException::REINTENTABLE, '503 simulado', (int) $b['intentos'], 3);
    $filaB = destinoEstado($pdo, $c1, $b['telefono_normalizado']);
    assertCola($filaB['estado'] === 'pendiente' && $filaB['bloqueado_hasta'] !== null, 'El reintento vuelve a pendiente con backoff.');
    $siguiente = ColaEnvios::reclamar('worker-prueba', $c1);
    assertCola($siguiente === null, 'El backoff debe impedir reclamar antes de tiempo.');

    $pdo->prepare('UPDATE campana_destinatarios SET bloqueado_hasta = CURRENT_TIMESTAMP - INTERVAL 1 MINUTE WHERE id = ?')
        ->execute([(int) $b['id']]);
    $b2 = ColaEnvios::reclamar('worker-prueba', $c1);
    assertCola($b2 !== null && (int) $b2['id'] === (int) $b['id'] && (int) $b2['intentos'] === 2, 'Tras el backoff se reclama de nuevo con intentos=2.');
    ColaEnvios::marcarFallo((int) $b2['id'], EnvioFalloException::REINTENTABLE, '503 simulado', (int) $b2['intentos'], 2);
    $filaB = destinoEstado($pdo, $c1, $b['telefono_normalizado']);
    assertCola($filaB['estado'] === 'fallido' && (int) $filaB['incierto'] === 0, 'Agotados los intentos queda fallido no incierto.');

    ColaEnvios::marcarFallo((int) $c['id'], EnvioFalloException::INCIERTO, 'timeout simulado', (int) $c['intentos'], 3);
    $filaC = destinoEstado($pdo, $c1, $c['telefono_normalizado']);
    assertCola($filaC['estado'] === 'fallido' && (int) $filaC['incierto'] === 1, 'El resultado incierto queda marcado.');

    $final = ColaEnvios::revisarFinalizacion($c1);
    assertCola($final === 'completada', 'Sin trabajo activo la campaña se completa.');
    $c1Db = Campana::buscarPorId($c1);
    assertCola($c1Db['estado'] === 'completada' && $c1Db['finalizada_en'] !== null, 'Quedan estado y sello de cierre.');

    // ---- SKIP LOCKED: dos conexiones no reciben el mismo destino ----
    $campanaIds[] = $c2 = Campana::crear(Campana::validarDatos([
        'nombre' => 'Cola C2 ' . $token,
        'mensaje' => 'Hola {{nombre}}.',
        'filtro_carrera' => $carrera,
    ]), $usuarioId);
    Campana::preparar($c2);
    Campana::autorizar($c2, $usuarioId, null);

    $config = require dirname(__DIR__) . '/config/database.php';
    $pdo2 = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $config['host'], $config['port'], $config['database'], $config['charset']),
        $config['username'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $sqlLotto = 'SELECT d.id FROM campana_destinatarios d JOIN campanas c ON c.id = d.campana_id
                 WHERE d.campana_id = ' . $c2 . " AND d.estado = 'pendiente' AND c.estado IN ('autorizada','en_envio')
                 ORDER BY d.id ASC LIMIT 1 FOR UPDATE OF d SKIP LOCKED";
    $pdo->beginTransaction();
    $claim1 = (int) $pdo->query($sqlLotto)->fetchColumn();
    $pdo2->beginTransaction();
    $inicio = microtime(true);
    $claim2 = (int) $pdo2->query($sqlLotto)->fetchColumn();
    $espera = microtime(true) - $inicio;
    $pdo->rollBack();
    $pdo2->rollBack();
    assertCola($claim1 > 0 && $claim2 > 0 && $claim1 !== $claim2, 'SKIP LOCKED debe entregar filas distintas sin bloquear.');
    assertCola($espera < 1.0, 'La segunda conexión no puede quedar bloqueada esperando.');

    // ---- Pausa, reanudación, cancelación y recuperación ----
    $campanaIds[] = $c3 = Campana::crear(Campana::validarDatos([
        'nombre' => 'Cola C3 ' . $token,
        'mensaje' => 'Hola {{nombre}}.',
        'filtro_carrera' => $carrera,
    ]), $usuarioId);
    Campana::preparar($c3);
    Campana::autorizar($c3, $usuarioId, null);

    assertCola(Campana::pausar($c3), 'pausar debe tener efecto desde autorizada.');
    assertCola(Campana::buscarPorId($c3)['estado'] === 'pausada', 'La campaña queda pausada.');
    assertCola(ColaEnvios::reclamar('worker-prueba', $c3) === null, 'Un worker no reclama campañas pausadas.');
    assertCola(Campana::reanudar($c3) && Campana::buscarPorId($c3)['estado'] === 'autorizada', 'Reanudar vuelve a autorizada si no había iniciado.');

    $d1 = ColaEnvios::reclamar('worker-prueba', $c3);
    assertCola($d1 !== null, 'Tras reanudar se puede reclamar.');
    // Simular worker muerto: el destino sigue en_proceso con bloqueo antiguo.
    $pdo->prepare('UPDATE campana_destinatarios SET bloqueado_en = CURRENT_TIMESTAMP - INTERVAL 10 MINUTE WHERE id = ?')
        ->execute([(int) $d1['id']]);
    $recuperacion = ColaEnvios::recuperarAbandonados(120);
    assertCola($recuperacion['total'] >= 1 && in_array($c3, $recuperacion['campanas'], true), 'Debe recuperar el destino abandonado.');
    $filaD1 = destinoEstado($pdo, $c3, $d1['telefono_normalizado']);
    assertCola($filaD1['estado'] === 'fallido' && (int) $filaD1['incierto'] === 1, 'Lo abandonado queda incierto, nunca reenviado a ciegas.');

    // Cancelar durante el envío: pendientes a omitidos, estado cancelada.
    assertCola(Campana::cancelar($c3), 'Se puede cancelar una campaña en envío.');
    $c3Db = Campana::buscarPorId($c3);
    assertCola($c3Db['estado'] === 'cancelada' && $c3Db['finalizada_en'] !== null, 'La cancelación sella el cierre.');
    $conteos = CampanaDestinatario::conteos($c3);
    assertCola($conteos['pendiente'] === 0 && $conteos['omitido'] === 2, 'Los pendientes se omiten al cancelar.');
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
    if ($pdo2 !== null) {
        unset($pdo2);
    }
}

fwrite(STDOUT, "OK: cola MySQL con reclamos, backoff, inciertos, pausa/reanudación, cancelación y recuperación.\n");
