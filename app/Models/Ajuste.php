<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;

final class Ajuste
{
    public static function obtener(string $clave, string $porDefecto = ''): string
    {
        $stmt = Database::connection()->prepare(
            'SELECT valor FROM ajustes_app WHERE clave = :clave LIMIT 1'
        );
        $stmt->execute(['clave' => $clave]);
        $valor = $stmt->fetchColumn();

        return $valor === false ? $porDefecto : (string) $valor;
    }

    public static function guardar(string $clave, string $valor, ?int $usuarioId): void
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO ajustes_app (clave, valor, actualizado_por)
             VALUES (:clave, :valor, :usuario)
             ON DUPLICATE KEY UPDATE
                valor = VALUES(valor),
                actualizado_por = VALUES(actualizado_por)'
        );
        $stmt->execute(['clave' => $clave, 'valor' => $valor, 'usuario' => $usuarioId]);
    }
}
