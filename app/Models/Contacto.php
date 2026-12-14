<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

final class Contacto
{
    public static function listar(
        string $busqueda,
        string $filtro,
        int $pagina,
        int $porPagina = 25
    ): array {
        $where = [];
        $params = [];

        if ($busqueda !== '') {
            $where[] = '(c.nombre LIKE ? OR c.telefono_original LIKE ?
                         OR c.telefono_normalizado LIKE ? OR c.matricula LIKE ?
                         OR c.carrera LIKE ? OR c.periodo LIKE ?)';
            $like = '%' . $busqueda . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        if ($filtro === 'excluidos') {
            $where[] = 'EXISTS (
                SELECT 1 FROM exclusiones e
                WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
            )';
        } elseif ($filtro === 'disponibles') {
            $where[] = 'NOT EXISTS (
                SELECT 1 FROM exclusiones e
                WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
            )';
        }

        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::connection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM contactos c' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $pagina = max(1, $pagina);
        $porPagina = max(1, min(100, $porPagina));
        $offset = ($pagina - 1) * $porPagina;
        $stmt = $pdo->prepare(
            'SELECT c.*, f.nombre AS fuente_nombre,
                    EXISTS (
                        SELECT 1 FROM exclusiones e
                        WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
                    ) AS excluido
             FROM contactos c
             LEFT JOIN fuentes_contactos f ON f.id = c.fuente_id'
             . $whereSql .
            ' ORDER BY c.nombre ASC, c.id DESC LIMIT ? OFFSET ?'
        );
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(count($params) + 1, $porPagina, PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['contactos' => $stmt->fetchAll(), 'total' => $total];
    }

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM contactos WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $contacto = $stmt->fetch();

        return $contacto ?: null;
    }

    /** Conteos reales para el dashboard (Fase 6). */
    public static function resumen(): array
    {
        $stmt = Database::connection()->query(
            'SELECT COUNT(*) AS total,
                    SUM(EXISTS (
                        SELECT 1 FROM exclusiones e
                        WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
                    )) AS excluidos,
                    SUM(c.creado_en >= CURRENT_TIMESTAMP - INTERVAL 30 DAY) AS recientes
             FROM contactos c'
        );
        $fila = $stmt->fetch();

        $total = (int) ($fila['total'] ?? 0);
        $excluidos = (int) ($fila['excluidos'] ?? 0);

        return [
            'total' => $total,
            'excluidos' => $excluidos,
            'disponibles' => $total - $excluidos,
            'recientes' => (int) ($fila['recientes'] ?? 0),
        ];
    }

    public static function buscarCoincidenciasPorTelefono(string $telefono, ?int $omitirId = null): array
    {
        $sql = 'SELECT id, nombre, telefono_original, telefono_normalizado
                FROM contactos WHERE telefono_normalizado = :telefono';
        $params = ['telefono' => $telefono];

        if ($omitirId !== null) {
            $sql .= ' AND id <> :omitir_id';
            $params['omitir_id'] = $omitirId;
        }
        $sql .= ' ORDER BY id ASC LIMIT 10';

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function telefonosExistentes(array $telefonos): array
    {
        $existentes = [];
        foreach (array_chunk(array_values(array_unique($telefonos)), 250) as $grupo) {
            if ($grupo === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($grupo), '?'));
            $stmt = Database::connection()->prepare(
                "SELECT DISTINCT telefono_normalizado
                 FROM contactos
                 WHERE telefono_normalizado IN ({$placeholders})"
            );
            $stmt->execute($grupo);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $telefono) {
                $existentes[(string) $telefono] = true;
            }
        }

        return $existentes;
    }

    public static function coincidenciasPorTelefonos(array $telefonos): array
    {
        $coincidencias = [];
        foreach (array_chunk(array_values(array_unique($telefonos)), 250) as $grupo) {
            if ($grupo === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($grupo), '?'));
            $stmt = Database::connection()->prepare(
                "SELECT id, nombre, telefono_normalizado
                 FROM contactos
                 WHERE telefono_normalizado IN ({$placeholders})
                 ORDER BY id ASC"
            );
            $stmt->execute($grupo);
            foreach ($stmt->fetchAll() as $contacto) {
                $coincidencias[$contacto['telefono_normalizado']][] = [
                    'id' => (int) $contacto['id'],
                    'nombre' => $contacto['nombre'],
                ];
            }
        }

        return $coincidencias;
    }

    public static function crear(array $datos, int $fuenteId, ?int $usuarioId): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO contactos
                (nombre, telefono_original, telefono_normalizado, matricula, carrera, periodo, fuente_id, creado_por)
             VALUES
                (:nombre, :telefono_original, :telefono_normalizado, :matricula, :carrera, :periodo, :fuente_id, :creado_por)'
        );
        $stmt->execute([
            'nombre' => $datos['nombre'],
            'telefono_original' => $datos['telefono_original'],
            'telefono_normalizado' => $datos['telefono_normalizado'],
            'matricula' => $datos['matricula'],
            'carrera' => $datos['carrera'],
            'periodo' => $datos['periodo'],
            'fuente_id' => $fuenteId,
            'creado_por' => $usuarioId,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public static function actualizar(int $id, array $datos): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE contactos
             SET nombre = :nombre,
                 telefono_original = :telefono_original,
                 telefono_normalizado = :telefono_normalizado,
                 matricula = :matricula,
                 carrera = :carrera,
                 periodo = :periodo
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'nombre' => $datos['nombre'],
            'telefono_original' => $datos['telefono_original'],
            'telefono_normalizado' => $datos['telefono_normalizado'],
            'matricula' => $datos['matricula'],
            'carrera' => $datos['carrera'],
            'periodo' => $datos['periodo'],
        ]);
    }

    /**
     * Elimina el contacto. Los destinos de campañas ya materializados
     * conservan su copia del nombre, teléfono y mensaje (la clave externa
     * queda libre, no se borra historial).
     */
    public static function eliminar(int $id): bool
    {
        $stmt = Database::connection()->prepare('DELETE FROM contactos WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }
}
