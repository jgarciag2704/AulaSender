<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

final class CampanaDestinatario
{
    public const ESTADOS = ['pendiente', 'en_proceso', 'enviado', 'fallido', 'omitido'];

    public static function listar(int $campanaId, string $filtro, int $pagina, int $porPagina = 25): array
    {
        $where = ['d.campana_id = :campana_id'];
        $params = ['campana_id' => $campanaId];

        if (in_array($filtro, self::ESTADOS, true)) {
            $where[] = 'd.estado = :estado';
            $params['estado'] = $filtro;
        } elseif ($filtro === 'incierto') {
            $where[] = "d.estado = 'fallido' AND d.incierto = 1";
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::connection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM campana_destinatarios d' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $pagina = max(1, $pagina);
        $porPagina = max(1, min(100, $porPagina));
        $stmt = $pdo->prepare(
            'SELECT d.* FROM campana_destinatarios d' . $whereSql .
            ' ORDER BY d.nombre_contacto ASC, d.id ASC LIMIT :limite OFFSET :desplazamiento'
        );
        foreach ($params as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limite', $porPagina, PDO::PARAM_INT);
        $stmt->bindValue(':desplazamiento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $stmt->execute();

        $destinatarios = [];
        foreach ($stmt->fetchAll() as $destinatario) {
            $destinatario['variables'] = json_decode((string) $destinatario['variables'], true) ?: [];
            $destinatarios[] = $destinatario;
        }

        return ['destinatarios' => $destinatarios, 'total' => $total];
    }

    /** @return array<string, int> Conteos por estado (e inciertos). */
    public static function conteos(int $campanaId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT estado, COUNT(*) AS cantidad,
                    SUM(estado = \'fallido\' AND incierto = 1) AS inciertos
             FROM campana_destinatarios
             WHERE campana_id = :campana_id
             GROUP BY estado'
        );
        $stmt->execute(['campana_id' => $campanaId]);

        $conteos = array_fill_keys(self::ESTADOS, 0);
        $incierto = 0;
        foreach ($stmt->fetchAll() as $fila) {
            $conteos[$fila['estado']] = (int) $fila['cantidad'];
            $incierto += (int) $fila['inciertos'];
        }
        $conteos['incierto'] = $incierto;

        return $conteos;
    }

    /** Métricas globales de envíos para el dashboard. */
    public static function metricasGlobales(): array
    {
        $stmt = Database::connection()->query(
            'SELECT COUNT(*) AS total,
                    SUM(estado = \'pendiente\') AS pendientes,
                    SUM(estado = \'en_proceso\') AS en_proceso,
                    SUM(estado = \'enviado\') AS enviados,
                    SUM(estado = \'fallido\') AS fallidos,
                    SUM(estado = \'fallido\' AND incierto = 1) AS inciertos,
                    SUM(estado = \'omitido\') AS omitidos,
                    SUM(enviado_en >= CURRENT_TIMESTAMP - INTERVAL 1 DAY) AS enviados_hoy,
                    SUM(enviado_en >= CURRENT_TIMESTAMP - INTERVAL 7 DAY) AS enviados_semana
             FROM campana_destinatarios'
        );
        $fila = $stmt->fetch() ?: [];
        $metricas = [];
        foreach (['total', 'pendientes', 'en_proceso', 'enviados', 'fallidos', 'inciertos', 'omitidos', 'enviados_hoy', 'enviados_semana'] as $clave) {
            $metricas[$clave] = (int) ($fila[$clave] ?? 0);
        }
        $gestionados = $metricas['enviados'] + $metricas['fallidos'];
        $metricas['exito_porcentaje'] = $gestionados > 0
            ? round($metricas['enviados'] / $gestionados * 100, 1)
            : null;

        return $metricas;
    }

    /**
     * Envíos por día (series sin inventar: días sin actividad valen 0).
     *
     * @return array<string, array{enviados:int, fallidos:int}>
     */
    public static function actividadDiaria(int $dias = 14): array
    {
        $desde = date('Y-m-d', strtotime('-' . ($dias - 1) . ' days'));
        $stmt = Database::connection()->prepare(
            "SELECT DATE(COALESCE(enviado_en, creado_en)) AS dia,
                    SUM(estado = 'enviado') AS enviados,
                    SUM(estado = 'fallido') AS fallidos
             FROM campana_destinatarios
             WHERE COALESCE(enviado_en, creado_en) >= :desde
             GROUP BY DATE(COALESCE(enviado_en, creado_en))"
        );
        $stmt->execute(['desde' => $desde]);
        $porDia = [];
        foreach ($stmt->fetchAll() as $fila) {
            $porDia[(string) $fila['dia']] = [
                'enviados' => (int) $fila['enviados'],
                'fallidos' => (int) $fila['fallidos'],
            ];
        }

        $serie = [];
        for ($i = $dias - 1; $i >= 0; $i--) {
            $dia = date('Y-m-d', strtotime('-' . $i . ' days'));
            $serie[$dia] = $porDia[$dia] ?? ['enviados' => 0, 'fallidos' => 0];
        }

        return $serie;
    }

    /**
     * Historial de envíos con filtros para el listado y la exportación.
     *
     * @param array{campana_id?:int|null, estado?:string|null, desde?:string|null,
     *              hasta?:string|null, buscar?:string|null} $filtros
     * @return array{destinatarios:array, total:int}
     */
    public static function listarHistorial(array $filtros, ?int $pagina = null, ?int $porPagina = null): array
    {
        [$where, $params] = self::condicionesHistorial($filtros);
        $whereSql = ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::connection();

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM campana_destinatarios d JOIN campanas c ON c.id = d.campana_id' . $whereSql
        );
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sql = 'SELECT d.*, c.nombre AS campana_nombre
                FROM campana_destinatarios d
                JOIN campanas c ON c.id = d.campana_id'
            . $whereSql . ' ORDER BY COALESCE(d.enviado_en, d.creado_en) DESC, d.id DESC';
        if ($pagina !== null) {
            $sql .= ' LIMIT :limite OFFSET :desplazamiento';
        }
        $stmt = $pdo->prepare($sql);
        foreach ($params as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor);
        }
        if ($pagina !== null) {
            $stmt->bindValue(':limite', max(1, min(100000, (int) $porPagina)), PDO::PARAM_INT);
            $stmt->bindValue(':desplazamiento', max(0, ($pagina - 1) * (int) $porPagina), PDO::PARAM_INT);
        }
        $stmt->execute();

        return ['destinatarios' => $stmt->fetchAll(), 'total' => $total];
    }

    /** @return array{0: string[], 1: array<string, scalar>} */
    private static function condicionesHistorial(array $filtros): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filtros['campana_id'])) {
            $where[] = 'd.campana_id = :campana_id';
            $params['campana_id'] = (int) $filtros['campana_id'];
        }
        $estado = $filtros['estado'] ?? null;
        if ($estado === 'incierto') {
            $where[] = "d.estado = 'fallido' AND d.incierto = 1";
        } elseif (in_array($estado, self::ESTADOS, true)) {
            $where[] = 'd.estado = :estado';
            $params['estado'] = $estado;
        }
        if (!empty($filtros['desde'])) {
            $where[] = 'd.enviado_en >= :desde';
            $params['desde'] = $filtros['desde'] . ' 00:00:00';
        }
        if (!empty($filtros['hasta'])) {
            $where[] = 'd.enviado_en <= :hasta';
            $params['hasta'] = $filtros['hasta'] . ' 23:59:59';
        }
        if (!empty($filtros['buscar'])) {
            $where[] = '(d.nombre_contacto LIKE :buscar
                          OR d.telefono_normalizado LIKE :buscar_tel
                          OR c.nombre LIKE :buscar_campana)';
            $like = '%' . $filtros['buscar'] . '%';
            $params['buscar'] = $like;
            $params['buscar_tel'] = $like;
            $params['buscar_campana'] = $like;
        }

        return [$where, $params];
    }

    /**
     * Huella de la poblacion materializada de una campana.
     *
     * Identifica LA LISTA, no solo su tamano: dos preparaciones con el mismo
     * numero de destinatarios pero distinta gente producen huellas distintas.
     * Se construye con COUNT + SUM(CRC32(...)) para que sea independiente del
     * orden de las filas y del tamano del resultado (GROUP_CONCAT se truncaria
     * con el group_concat_max_len por defecto y daria huellas falsas).
     *
     * Devuelve null si la campana aun no tiene destinatarios.
     */
    public static function selloPoblacion(int $campanaId): ?string
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CRC32(CONCAT(telefono_normalizado, '|', SHA2(mensaje_renderizado, 256)))), 0) AS firma
             FROM campana_destinatarios
             WHERE campana_id = :campana_id"
        );
        $stmt->execute(['campana_id' => $campanaId]);
        $fila = $stmt->fetch();
        $total = (int) ($fila['total'] ?? 0);
        if ($total === 0) {
            return null;
        }

        return hash('sha256', $total . '|' . (string) $fila['firma']);
    }

    /** Opciones de campaña para el filtro del historial. */
    public static function campanasParaFiltro(int $limite = 300): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, nombre, estado FROM campanas ORDER BY actualizado_en DESC LIMIT :limite'
        );
        $stmt->bindValue(':limite', max(1, $limite), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /** Primeros destinatarios con su mensaje ya renderizado, para previsualizar. */
    public static function muestra(int $campanaId, int $limite = 5): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT nombre_contacto, telefono_normalizado, mensaje_renderizado
             FROM campana_destinatarios
             WHERE campana_id = :campana_id
             ORDER BY nombre_contacto ASC, id ASC
             LIMIT :limite'
        );
        $stmt->bindValue(':campana_id', $campanaId, PDO::PARAM_INT);
        $stmt->bindValue(':limite', max(1, min(25, $limite)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
