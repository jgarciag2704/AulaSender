<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\InstanciaWhatsapp;
use App\Services\Auditoria;
use App\Services\ColaEnvios;
use App\Services\Database;
use App\Services\EnvioFalloException;
use App\Services\EvolutionApiClient;
use App\Services\EvolutionConfiguracion;
use App\Services\GatewayEnvio;
use App\Services\GatewayEvolution;
use App\Services\GatewaySimulado;

// Nota: el archivo esta en namespace global, por eso PDOException se escribe
// directo; anadir 'use PDOException;' solo genera un aviso de no-effect.

/**
 * Worker de envíos (Fase 5). Reclama destinos pendientes de campañas
 * autorizadas con bloqueo atómico, los envía respetando el ritmo configurado
 * y clasifica los resultados. Con --simular no contacta Evolution.
 */
$opciones = parseOpts($argv ?? []);
$lote = (int) ($opciones['lote'] ?? 0);
$loop = isset($opciones['loop']);
$campanaId = isset($opciones['campana']) ? (int) $opciones['campana'] : null;
$simular = $opciones['simular'] ?? null;
$maxIntentos = max(1, (int) ($opciones['max-reintentos'] ?? env('WORKER_MAX_RETRIES', 3)));
$abandonoSegundos = max(1, (int) ($opciones['abandono-segundos'] ?? env('WORKER_ABANDONED_JOB_TIMEOUT_SECONDS', 120)));
$pollMs = max(100, (int) ($opciones['poll-ms'] ?? env('WORKER_POLL_INTERVAL_MS', 2000)));
$delayBase = max(0, (int) ($opciones['delay-segundos'] ?? env('WORKER_SEND_DELAY_SECONDS', 8)));

if ($simular !== null && !in_array($simular, ['ok', 'reintentable', 'permanente', 'incierto', 'crash'], true)) {
    fwrite(STDERR, "Modo de simulación inválido: {$simular}\n");
    exit(2);
}

$workerId = gethostname() . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
$gateway = null;
$clienteReal = null;
$estadoInstancia = ['state' => null, 'checked' => 0.0];

if ($simular === null) {
    try {
        [$gateway, $clienteReal] = construirGatewayReal();
    } catch (Throwable $exception) {
        fwrite(STDERR, 'No se pudo preparar el gateway de Evolution: ' . $exception->getMessage() . "\n");
        exit(1);
    }
} elseif ($simular !== 'crash') {
    $gateway = new GatewaySimulado($simular);
}

logLine("worker {$workerId} iniciado" . ($simular !== null ? " (simulación: {$simular})" : ''));
$recuperados = ColaEnvios::recuperarAbandonados($abandonoSegundos);
if ($recuperados['total'] > 0) {
    logLine("recuperados {$recuperados['total']} destinos abandonados (marcados inciertos para revisión)");
    foreach ($recuperados['campanas'] as $campanaAfectada) {
        cerrarCampana($campanaAfectada);
    }
}

$enviados = 0;
$estadoPrevio = null;
$sinTrabajoPrevio = false;
while (true) {
    try {
        if ($simular === null) {
            $estado = estadoInstanciaReciente($clienteReal, $estadoInstancia);
            if ($estado !== $estadoPrevio) {
                logLine('estado de instancia: ' . ($estado ?? 'desconocido'));
                $estadoPrevio = $estado;
            }
            if ($estado !== 'open') {
                if (!$loop) {
                    exit(3);
                }
                usleep($pollMs * 1000);
                continue;
            }
        }

        $destino = ColaEnvios::reclamar($workerId, $campanaId);
        if ($destino === null) {
            if ($enviados === 0 && !$sinTrabajoPrevio) {
                logLine('sin trabajo pendiente');
                $sinTrabajoPrevio = true;
            }
            foreach (ColaEnvios::finalizarColgadas() as $campanaCerrada) {
                Auditoria::registrar(null, 'campana_completada', 'campanas', $campanaCerrada);
                logLine("campaña {$campanaCerrada} cerrada como completada (sin trabajo restante)");
            }
            if ($loop) {
                $enviados = 0;
                usleep($pollMs * 1000);
                continue;
            }
            break;
        }

        if ($simular === 'crash') {
            logLine('simulación de corte tras reclamar el destino #' . $destino['id']);
            exit(70);
        }
        $sinTrabajoPrevio = false;

        $mensaje = (string) $destino['mensaje_renderizado'];
        $telefono = (string) $destino['telefono_normalizado'];
        try {
            $messageId = $gateway->enviar($telefono, $mensaje);
            ColaEnvios::marcarEnviado((int) $destino['id'], $messageId);
            logLine("enviado destino #{$destino['id']} (campaña {$destino['campana_id']}) id={$messageId}");
        } catch (EnvioFalloException $fallo) {
            $estadoFinal = ColaEnvios::marcarFallo(
                (int) $destino['id'],
                $fallo->tipo,
                $fallo->getMessage(),
                (int) $destino['intentos'],
                $maxIntentos
            );
            logLine(
                "fallo {$fallo->tipo} destino #{$destino['id']} → {$estadoFinal}: {$fallo->getMessage()}"
            );
        }

        $finalizo = cerrarCampana((int) $destino['campana_id']);

        $enviados++;
        if ($lote > 0 && $enviados >= $lote) {
            break;
        }

        $delay = max($delayBase, (int) ($destino['delay_segundos_campana'] ?? 0));
        if ($delay > 0 && ($loop || $enviados < $lote || $lote === 0)) {
            sleep($delay);
        }
    } catch (Throwable $exception) {
        logLine('ERROR: ' . $exception->getMessage());
        // Si el fallo viene de la base (reinicio de MySQL, wait_timeout), el
        // singleton guarda un handle muerto: sin esto el worker reintentaria
        // para siempre contra la misma conexion inutil.
        Database::reconectar('ciclo del worker fallo: ' . $exception->getMessage());
        // Se fuerza reconsultar el estado en el siguiente ciclo.
        $estadoInstancia['checked'] = 0.0;
        $estadoInstancia['state'] = null;
        if (!$loop) {
            exit(1);
        }
        sleep(5);
    }
}

logLine("terminado; procesados {$enviados} destinos en esta ejecución");
exit(0);

/**
 * Consulta el estado de la instancia con caché de 30 s para no abrumar a
 * Evolution entre envíos.
 */
function estadoInstanciaReciente(EvolutionApiClient $cliente, array &$cache): ?string
{
    if (microtime(true) - $cache['checked'] < 30.0) {
        return $cache['state'];
    }
    $cache['checked'] = microtime(true);
    try {
        $instancia = InstanciaWhatsapp::obtener();
        $respuesta = $cliente->obtenerEstado((string) $instancia['nombre_instancia']);
        InstanciaWhatsapp::actualizarEstado($respuesta['instance']['state']);
        return $cache['state'] = $respuesta['instance']['state'];
    } catch (Throwable $exception) {
        logLine('advertencia: no se pudo consultar el estado de la instancia: ' . $exception->getMessage());
        if ($exception instanceof PDOException) {
            // Error de base de datos, no de Evolution: hay que descartar el
            // handle, o este catch silenciaria la caida para siempre (el bucle
            // hace continue y jamas llega al catch general).
            Database::reconectar('lectura de instancia fallo');
            $cache['checked'] = 0.0;
        }
        return $cache['state'] = null;
    }
}

/** @return array{0: GatewayEnvio, 1: EvolutionApiClient} */
function construirGatewayReal(): array
{
    $instancia = InstanciaWhatsapp::obtener();
    if ($instancia === null) {
        throw new RuntimeException('No hay configuración de Evolution guardada.');
    }
    $cliente = EvolutionConfiguracion::cliente();
    return [new GatewayEvolution($cliente, (string) $instancia['nombre_instancia']), $cliente];
}

function parseOpts(array $argv): array
{
    $opciones = [];
    foreach ($argv as $indice => $argumento) {
        if ($indice === 0) {
            continue;
        }
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argumento, $m)) {
            $opciones[$m[1]] = $m[2] ?? true;
        }
    }
    return $opciones;
}

function logLine(string $mensaje): void
{
    $linea = '[' . date('Y-m-d H:i:s') . '] ' . $mensaje . PHP_EOL;
    fwrite(STDOUT, $linea);
    $log = dirname(__DIR__) . '/storage/logs/worker.log';
    if (is_dir(dirname($log))) {
        @file_put_contents($log, $linea, FILE_APPEND | LOCK_EX);
    }
}

/** Cierra la campaña si ya no quedó trabajo; registra auditoría al hacerlo. */
function cerrarCampana(int $campanaId): ?string
{
    $finalizo = ColaEnvios::revisarFinalizacion($campanaId);
    if ($finalizo !== null) {
        Auditoria::registrar(null, 'campana_' . $finalizo, 'campanas', $campanaId);
        logLine("campaña {$campanaId} finalizada: {$finalizo}");
    }
    return $finalizo;
}
