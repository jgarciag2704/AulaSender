<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use InvalidArgumentException;
use PDO;

/**
 * Catálogo de carreras. Los nombres provienen del formato en papel y se siembran
 * en database/009_aspirantes_carreras.sql.
 *
 * La unicidad se apoya en la colación utf8mb4_unicode_ci de uq_carreras_nombre,
 * que ya es insensible a mayúsculas y a acentos: no hace falta una columna
 * «normalizada» aparte.
 */
final class Carrera
{
    /** Solo las activas: alimentan el formulario de registro. */
    public static function listar(): array
    {
        $stmt = Database::connection()->query(
            'SELECT * FROM carreras WHERE activo = 1 ORDER BY orden ASC, nombre ASC'
        );

        return $stmt->fetchAll();
    }

    public static function listarTodas(): array
    {
        $stmt = Database::connection()->query(
            'SELECT * FROM carreras ORDER BY activo DESC, orden ASC, nombre ASC'
        );

        return $stmt->fetchAll();
    }

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM carreras WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $carrera = $stmt->fetch();

        return $carrera ?: null;
    }

    /**
     * Devuelve únicamente los ids que existen y están activos, preservando el
     * orden de catálogo (no el orden de llegada del formulario).
     *
     * @param int[] $ids
     * @return int[]
     */
    public static function idsValidosActivos(array $ids): array
    {
        $ids = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $ids)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT id FROM carreras
             WHERE activo = 1 AND id IN ({$placeholders})
             ORDER BY orden ASC, nombre ASC"
        );
        foreach ($ids as $indice => $id) {
            $stmt->bindValue($indice + 1, $id, PDO::PARAM_INT);
        }
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Rechaza ids que no corresponden a una carrera activa. El formulario manda
     * casillas; si alguna ya no existe o se desactivó, conviene avisar en lugar
     * de guardar una selección silenciosamente incompleta.
     *
     * @param mixed $ids
     * @return int[]
     */
    public static function validarSeleccion(mixed $ids, int $maximo = 30): array
    {
        if (!is_array($ids)) {
            throw new InvalidArgumentException('La selección de carreras no es válida.');
        }
        if (count($ids) > $maximo) {
            throw new InvalidArgumentException("No se admiten más de {$maximo} carreras por aspirante.");
        }

        $solicitados = [];
        foreach ($ids as $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('La selección de carreras no es válida.');
            }
            $solicitados[] = $id;
        }
        $solicitados = array_values(array_unique($solicitados));
        if ($solicitados === []) {
            return [];
        }

        $validos = self::idsValidosActivos($solicitados);
        if (count($validos) !== count($solicitados)) {
            throw new InvalidArgumentException(
                'Alguna carrera seleccionada ya no está disponible. Recarga la página y vuelve a marcarla.'
            );
        }

        return $validos;
    }
}
