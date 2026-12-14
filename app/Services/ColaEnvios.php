<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Campana;
use PDO;

/**
 * Cola MySQL de envíos sobre campana_destinatarios. Reclama con
 * FOR UPDATE SKIP LOCKED (MySQL 8) para permitir múltiples workers sin
 * duplicar destinos, registra bloqueos y separa fallos permanentes,
 * reintentables y resultados inciertos.
 */
final class ColaEnvios
{
    /**
     * Reclama el siguiente destino pendiente. Devuelve null si no hay
     * trabajo disponible. Incrementa intentos al reclamar: si el worker muere
     * el intento ya queda contabilizado en la recuperación.
     *
     * @return array<string, mixed>|null
     */
    public static function reclamar(string $workerId, ?int $campanaId = null): ?array
    {
        $pdo = Database::connection();
        $sql = 'SELECT d.*, c.nombre AS campana_nombre, c.mensaje AS campana_mensaje,
                       c.delay_segundos AS delay_segundos_campana
                FROM campana_destinatarios d
                JOIN campanas c ON c.id = d.campana_id
                WHERE d.estado = \'pendiente\'
                  AND c.estado IN (\'autorizada\', \'en_envio\')
                  AND (d.bloqueado_hasta IS NULL OR d.bloqueado_hasta <= CURRENT_TIMESTAMP)';
        $params = [];
        if ($campanaId !== null) {
            $sql .= ' AND d.campana_id = :campana_id';
            $params['campana_id'] = $campanaId;
        }
        $sql .= ' ORDER BY c.creado_en ASC, d.id ASC LIMIT 1 FOR UPDATE OF d SKIP LOCKED';

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare($sql);
            foreach ($params as $clave => $valor) {
                $stmt->bindValue(':' . $clave, $valor, PDO::PARAM_INT);
            }
            $stmt->execute();
            $destino = $stmt->fetch();
            if ($destino === false) {
                $pdo->rollBack();
                return null;
            }

            $claim = $pdo->prepare(
                'UPDATE campana_destinatarios
                 SET estado = \'en_proceso\',
                     intentos = intentos + 1,
                     bloqueado_por = :worker,
                     bloqueado_en = CURRENT_TIMESTAMP,
                     bloqueado_hasta = CURRENT_TIMESTAMP + INTERVAL :minutos MINUTE
                 WHERE id = :id AND estado = \'pendiente\''
            );
            $claim->execute([
                'worker' => $workerId,
                'id' => (int) $destino['id'],
                'minutos' => 10,
            ]);

            $arranque = $pdo->prepare(
                'UPDATE campanas
                 SET estado = \'en_envio\', iniciada_en = COALESCE(iniciada_en, CURRENT_TIMESTAMP)
                 WHERE id = :id AND estado = \'autorizada\''
            );
            $arranque->execute(['id' => (int) $destino['campana_id']]);

            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        $destino['variables'] = json_decode((string) $destino['variables'], true) ?: [];
        $destino['intentos'] = (int) $destino['intentos'] + 1;
        return $destino;
    }

    public static function marcarEnviado(int $destinoId, string $messageId): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE campana_destinatarios
             SET estado = \'enviado\',
                 evolution_message_id = :message_id,
                 enviado_en = CURRENT_TIMESTAMP,
                 ultimo_error = NULL,
                 incierto = 0,
                 bloqueado_por = NULL,
                 bloqueado_en = NULL,
                 bloqueado_hasta = NULL
             WHERE id = :id'
        );
        $stmt->execute(['id' => $destinoId, 'message_id' => $messageId]);
    }

    /**
     * Aplica el resultado de un intento según su clasificación.
     *
     * @return string Estado final del destino tras marcarlo.
     */
    public static function marcarFallo(int $destinoId, string $tipo, string $error, int $intentos, int $maxIntentos): string
    {
        $error = mb_substr($error, 0, 255);
        $pdo = Database::connection();

        if ($tipo === EnvioFalloException::PERMANENTE) {
            $estado = 'fallido';
            $incierto = 0;
            $hasta = 'NULL';
        } elseif ($tipo === EnvioFalloException::REINTENTABLE && $intentos < $maxIntentos) {
            // Vuelve a pendiente con respaldo exponencial simple (2, 4, 8... min).
            $estado = 'pendiente';
            $incierto = 0;
            $hasta = 'CURRENT_TIMESTAMP + INTERVAL ' . (2 ** $intentos) . ' MINUTE';
        } elseif ($tipo === EnvioFalloException::REINTENTABLE) {
            $estado = 'fallido';
            $incierto = 0;
            $hasta = 'NULL';
        } else {
            // INCIERTO o reintentable agotado: queda como fallido marcado
            // como resultado no confirmado; nunca se reenvía automáticamente.
            $estado = 'fallido';
            $incierto = 1;
            $hasta = 'NULL';
        }

        $stmt = $pdo->prepare(
            'UPDATE campana_destinatarios
             SET estado = :estado,
                 incierto = :incierto,
                 ultimo_error = :error,
                 bloqueado_por = NULL,
                 bloqueado_en = NULL,
                 bloqueado_hasta = ' . $hasta . '
             WHERE id = :id'
        );
        $stmt->execute([
            'estado' => $estado,
            'incierto' => $incierto,
            'error' => $error,
            'id' => $destinoId,
        ]);

        return $estado;
    }

    /**
     * Recupera destinos abandonados por workers que murieron en el intento.
     * El resultado se desconoce, así que se marca fallido + incierto para
     * revisión manual en lugar de reenviar a ciegas.
     *
     * @return array{total:int, campanas:int[]}
     */
    public static function recuperarAbandonados(int $segundos): array
    {
        $pdo = Database::connection();
        $previas = $pdo->prepare(
            'SELECT DISTINCT campana_id FROM campana_destinatarios
             WHERE estado = \'en_proceso\'
               AND bloqueado_en < CURRENT_TIMESTAMP - INTERVAL :segundos SECOND'
        );
        $previas->bindValue(':segundos', max(1, $segundos), PDO::PARAM_INT);
        $previas->execute();
        $campanas = array_map('intval', $previas->fetchAll(PDO::FETCH_COLUMN));

        $stmt = $pdo->prepare(
            'UPDATE campana_destinatarios
             SET estado = \'fallido\',
                 incierto = 1,
                 ultimo_error = \'Resultado no confirmado tras corte del worker; verificar manualmente.\',
                 bloqueado_por = NULL,
                 bloqueado_en = NULL,
                 bloqueado_hasta = NULL
             WHERE estado = \'en_proceso\'
               AND bloqueado_en < CURRENT_TIMESTAMP - INTERVAL :segundos SECOND'
        );
        $stmt->bindValue(':segundos', max(1, $segundos), PDO::PARAM_INT);
        $stmt->execute();

        return ['total' => $stmt->rowCount(), 'campanas' => $campanas];
    }

    /**
     * Cierra campañas en envío que ya no tienen trabajo pendiente ni en
     * proceso (p. ej. si el worker murió justo tras escribir el último
     * resultado). Devuelve los ids de campañas cerradas.
     *
     * @return int[]
     */
    public static function finalizarColgadas(): array
    {
        $pdo = Database::connection();
        $pendientes = $pdo->query(
            'SELECT c.id FROM campanas c
             WHERE c.estado = \'en_envio\'
               AND NOT EXISTS (
                   SELECT 1 FROM campana_destinatarios d
                   WHERE d.campana_id = c.id AND d.estado IN (\'pendiente\', \'en_proceso\')
               )'
        )->fetchAll(PDO::FETCH_COLUMN);

        $cerradas = [];
        foreach ($pendientes as $campanaId) {
            $final = self::revisarFinalizacion((int) $campanaId);
            if ($final !== null) {
                $cerradas[] = (int) $campanaId;
            }
        }

        return $cerradas;
    }

    /**
     * Cierra la campaña cuando ya no queda trabajo. Si fue cancelada durante
     * el envío conserva "cancelada"; si quedó algún incierto/fallido también
     * completa, pues el worker no reenvía sin revisión.
     */
    public static function revisarFinalizacion(int $campanaId): ?string
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT estado FROM campanas WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $campanaId]);
        $estado = $stmt->fetchColumn();
        if (!in_array($estado, ['en_envio', 'autorizada'], true)) {
            return null;
        }

        $activos = $pdo->prepare(
            'SELECT COUNT(*) FROM campana_destinatarios
             WHERE campana_id = :id AND estado IN (\'pendiente\', \'en_proceso\')'
        );
        $activos->execute(['id' => $campanaId]);
        if ((int) $activos->fetchColumn() > 0) {
            return null;
        }

        $final = 'completada';
        $cierre = $pdo->prepare(
            'UPDATE campanas
             SET estado = :estado, finalizada_en = CURRENT_TIMESTAMP
             WHERE id = :id AND estado = :esperado'
        );
        $cierre->execute(['estado' => $final, 'esperado' => $estado, 'id' => $campanaId]);

        return $cierre->rowCount() === 1 ? $final : null;
    }

    /** Estado de una campaña autorizada a la espera del worker. */
    public static function campanaLista(int $campanaId): bool
    {
        $campana = Campana::buscarPorId($campanaId);
        return in_array($campana['estado'] ?? '', ['autorizada', 'en_envio'], true);
    }
}
