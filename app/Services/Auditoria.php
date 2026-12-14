<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

final class Auditoria
{
    public static function registrar(
        ?int $usuarioId,
        string $accion,
        string $entidad,
        ?int $entidadId = null,
        array $detalle = []
    ): void {
        $stmt = Database::connection()->prepare(
            'INSERT INTO auditoria (usuario_id, accion, entidad, entidad_id, detalle, ip)
             VALUES (:usuario_id, :accion, :entidad, :entidad_id, :detalle, :ip)'
        );
        $stmt->execute([
            'usuario_id' => $usuarioId,
            'accion' => $accion,
            'entidad' => $entidad,
            'entidad_id' => $entidadId,
            'detalle' => json_encode($detalle, JSON_UNESCAPED_UNICODE),
            // IP real del cliente: detras del proxy del VPS, REMOTE_ADDR seria
            // siempre la misma y la auditoria no diria desde donde se opero.
            'ip' => DireccionCliente::resolver(),
        ]);
    }

    /** Últimos eventos para el panel; solo usuarios autenticados ven su pantalla. */
    public static function recientes(int $limite = 12): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.*, u.nombre AS usuario_nombre
             FROM auditoria a
             LEFT JOIN usuarios u ON u.id = a.usuario_id
             ORDER BY a.id DESC
             LIMIT :limite'
        );
        $stmt->bindValue(':limite', max(1, min(100, $limite)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
