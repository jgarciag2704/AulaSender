<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

/**
 * Carrera de interés marcada por cada aspirante (muchos a muchos).
 *
 * La unicidad (aspirante, carrera) la pone la base de datos con
 * uq_aspirante_carrera, no la aplicación: marcar dos veces la misma casilla no
 * es un estado válido del negocio.
 */
final class AspiranteCarrera
{
    /**
     * Reemplaza la selección completa del aspirante.
     *
     * Se hace en un mismo bloque DELETE + INSERT para que «desmarcar» sea
     * realmente quitar, sin dejar huerfanos. Los ids ya vienen validados y
     * ordenados por Carrera::validarSeleccion().
     *
     * @param int[] $carreraIds
     */
    public static function reemplazar(int $aspiranteId, array $carreraIds): int
    {
        $pdo = Database::connection();
        $eliminar = $pdo->prepare('DELETE FROM aspirante_carreras WHERE aspirante_id = :aspirante_id');
        $eliminar->execute(['aspirante_id' => $aspiranteId]);

        if ($carreraIds === []) {
            return 0;
        }

        $placeholders = [];
        $valores = [];
        foreach (array_values($carreraIds) as $indice => $carreraId) {
            $placeholders[] = '(:aspirante_' . $indice . ', :carrera_' . $indice . ')';
            $valores['aspirante_' . $indice] = $aspiranteId;
            $valores['carrera_' . $indice] = $carreraId;
        }

        $insertar = $pdo->prepare(
            'INSERT INTO aspirante_carreras (aspirante_id, carrera_id) VALUES '
            . implode(', ', $placeholders)
        );
        $insertar->execute($valores);

        return count($carreraIds);
    }

    /**
     * Carreras de muchos aspirantes en una sola consulta.
     *
     * El listado mostraría 25 aspirantes por página; leer uno por uno con
     * porAspirante() serían 25 consultas (N+1). Aquí se agrupa con IN, igual que
     * Contacto::coincidenciasPorTelefonos() agrupa los suyos.
     *
     * @param int[] $aspiranteIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function mapaPorAspirantes(array $aspiranteIds): array
    {
        $mapa = [];
        $aspiranteIds = array_values(array_unique(array_map('intval', $aspiranteIds)));
        if ($aspiranteIds === []) {
            return $mapa;
        }

        foreach (array_chunk($aspiranteIds, 250) as $grupo) {
            $placeholders = implode(',', array_fill(0, count($grupo), '?'));
            $stmt = Database::connection()->prepare(
                "SELECT ac.aspirante_id, c.id, c.nombre, c.activo
                 FROM aspirante_carreras ac
                 JOIN carreras c ON c.id = ac.carrera_id
                 WHERE ac.aspirante_id IN ({$placeholders})
                 ORDER BY ac.aspirante_id ASC, c.orden ASC, c.nombre ASC"
            );
            $stmt->execute($grupo);
            foreach ($stmt->fetchAll() as $fila) {
                $mapa[(int) $fila['aspirante_id']][] = [
                    'id' => (int) $fila['id'],
                    'nombre' => $fila['nombre'],
                    'activo' => (int) $fila['activo'],
                ];
            }
        }

        return $mapa;
    }

    /**
     * Carreras del aspirante, en el orden del catálogo (no el de inserción).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function porAspirante(int $aspiranteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT c.id, c.nombre, c.activo
             FROM aspirante_carreras ac
             JOIN carreras c ON c.id = ac.carrera_id
             WHERE ac.aspirante_id = :aspirante_id
             ORDER BY c.orden ASC, c.nombre ASC'
        );
        $stmt->bindValue(':aspirante_id', $aspiranteId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
