<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

final class Importacion
{
    public static function crear(
        int $fuenteId,
        string $nombreArchivo,
        string $rutaAlmacenamiento,
        string $formato,
        ?int $usuarioId
    ): int {
        $stmt = Database::connection()->prepare(
            'INSERT INTO importaciones
                (fuente_id, nombre_archivo, ruta_almacenamiento, formato, creado_por)
             VALUES
                (:fuente_id, :nombre_archivo, :ruta_almacenamiento, :formato, :creado_por)'
        );
        $stmt->execute([
            'fuente_id' => $fuenteId,
            'nombre_archivo' => $nombreArchivo,
            'ruta_almacenamiento' => $rutaAlmacenamiento,
            'formato' => $formato,
            'creado_por' => $usuarioId,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public static function listar(): array
    {
        $stmt = Database::connection()->query(
            'SELECT i.*, f.nombre AS fuente_nombre, u.nombre AS usuario_nombre
             FROM importaciones i
             JOIN fuentes_contactos f ON f.id = i.fuente_id
             LEFT JOIN usuarios u ON u.id = i.creado_por
             ORDER BY i.creado_en DESC, i.id DESC
             LIMIT 100'
        );

        return $stmt->fetchAll();
    }

    /** Importaciones de los últimos 30 días para el dashboard. */
    public static function resumen(int $dias = 30): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) AS total,
                    SUM(estado = \'completada\') AS completadas,
                    COALESCE(SUM(CASE WHEN estado = \'completada\' THEN filas_importadas ELSE 0 END), 0) AS filas
             FROM importaciones
             WHERE creado_en >= CURRENT_TIMESTAMP - INTERVAL :dias DAY'
        );
        $stmt->bindValue(':dias', max(1, $dias), PDO::PARAM_INT);
        $stmt->execute();
        $fila = $stmt->fetch() ?: [];

        return [
            'total' => (int) ($fila['total'] ?? 0),
            'completadas' => (int) ($fila['completadas'] ?? 0),
            'filas' => (int) ($fila['filas'] ?? 0),
        ];
    }

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM importaciones WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $importacion = $stmt->fetch();

        return $importacion ?: null;
    }

    public static function guardarMapeo(int $id, array $mapeo, int $filasTotal): void
    {
        $stmt = Database::connection()->prepare(
            "UPDATE importaciones
             SET mapeo = :mapeo, estado = 'previsualizada', filas_total = :filas_total
             WHERE id = :id AND estado IN ('subida', 'previsualizada')"
        );
        $stmt->execute([
            'id' => $id,
            'mapeo' => json_encode($mapeo, JSON_THROW_ON_ERROR),
            'filas_total' => $filasTotal,
        ]);
    }

    public static function finalizar(int $id, array $conteos): void
    {
        $stmt = Database::connection()->prepare(
            "UPDATE importaciones
             SET estado = 'completada',
                 filas_total = :filas_total,
                 filas_importadas = :filas_importadas,
                 filas_duplicadas = :filas_duplicadas,
                 filas_excluidas = :filas_excluidas,
                 filas_invalidas = :filas_invalidas,
                 finalizado_en = CURRENT_TIMESTAMP
             WHERE id = :id AND estado = 'previsualizada'"
        );
        $stmt->execute([
            'id' => $id,
            'filas_total' => $conteos['total'],
            'filas_importadas' => $conteos['importadas'],
            'filas_duplicadas' => $conteos['duplicadas'],
            'filas_excluidas' => $conteos['excluidas'],
            'filas_invalidas' => $conteos['invalidas'],
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('La importación ya no está disponible para confirmarse.');
        }
    }
}
