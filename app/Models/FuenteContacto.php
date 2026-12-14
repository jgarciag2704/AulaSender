<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use RuntimeException;

final class FuenteContacto
{
    public static function idRegistroManual(): int
    {
        $stmt = Database::connection()->prepare(
            "SELECT id FROM fuentes_contactos WHERE tipo = 'manual' LIMIT 1"
        );
        $stmt->execute();
        $id = $stmt->fetchColumn();

        if ($id === false) {
            throw new RuntimeException('No existe la fuente de contactos manual.');
        }

        return (int) $id;
    }

    public static function crearImportacion(string $nombre, string $tipo, ?int $usuarioId): int
    {
        if (!in_array($tipo, ['csv', 'xlsx'], true)) {
            throw new RuntimeException('Formato de fuente de importación no válido.');
        }

        $stmt = Database::connection()->prepare(
            'INSERT INTO fuentes_contactos (nombre, tipo, creado_por)
             VALUES (:nombre, :tipo, :creado_por)'
        );
        $stmt->execute([
            'nombre' => $nombre,
            'tipo' => $tipo,
            'creado_por' => $usuarioId,
        ]);

        return (int) Database::connection()->lastInsertId();
    }
}
