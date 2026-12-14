<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;

final class Exclusion
{
    public static function buscarPorTelefono(string $telefono): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM exclusiones WHERE telefono_normalizado = :telefono LIMIT 1'
        );
        $stmt->execute(['telefono' => $telefono]);
        $exclusion = $stmt->fetch();

        return $exclusion ?: null;
    }

    public static function excluir(string $telefono, ?string $motivo, ?int $usuarioId): void
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO exclusiones (telefono_normalizado, motivo, activo, creado_por)
             VALUES (:telefono, :motivo, 1, :usuario_id)
             ON DUPLICATE KEY UPDATE
                motivo = :motivo_actualizado,
                activo = 1,
                creado_por = :usuario_actualizado,
                actualizado_en = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'telefono' => $telefono,
            'motivo' => $motivo,
            'usuario_id' => $usuarioId,
            'motivo_actualizado' => $motivo,
            'usuario_actualizado' => $usuarioId,
        ]);
    }

    public static function reactivar(string $telefono): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE exclusiones SET activo = 0 WHERE telefono_normalizado = :telefono AND activo = 1'
        );
        $stmt->execute(['telefono' => $telefono]);
    }

    public static function telefonosActivos(array $telefonos): array
    {
        $excluidos = [];
        foreach (array_chunk(array_values(array_unique($telefonos)), 250) as $grupo) {
            if ($grupo === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($grupo), '?'));
            $stmt = Database::connection()->prepare(
                "SELECT telefono_normalizado
                 FROM exclusiones
                 WHERE activo = 1 AND telefono_normalizado IN ({$placeholders})"
            );
            $stmt->execute($grupo);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $telefono) {
                $excluidos[(string) $telefono] = true;
            }
        }

        return $excluidos;
    }
}
