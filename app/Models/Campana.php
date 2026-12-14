<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use App\Services\RenderizadorMensajes;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class Campana
{
    public const ESTADOS_LISTA = [
        'borrador', 'en_revision', 'autorizada', 'en_envio',
        'pausada', 'completada', 'cancelada',
    ];

    public static function listar(string $busqueda, string $filtro, int $pagina, int $porPagina = 25): array
    {
        $where = [];
        $params = [];

        if ($busqueda !== '') {
            $where[] = 'cam.nombre LIKE ?';
            $params[] = '%' . $busqueda . '%';
        }
        if (in_array($filtro, self::ESTADOS_LISTA, true)) {
            $where[] = 'cam.estado = ?';
            $params[] = $filtro;
        }

        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::connection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM campanas cam' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $pagina = max(1, $pagina);
        $porPagina = max(1, min(100, $porPagina));
        $offset = ($pagina - 1) * $porPagina;
        $stmt = $pdo->prepare(
            'SELECT cam.*, u.nombre AS creador_nombre,'
            . ' (SELECT COUNT(*) FROM campana_destinatarios d'
            . '  WHERE d.campana_id = cam.id AND d.estado = \'pendiente\') AS pendientes'
            . ' FROM campanas cam'
            . ' LEFT JOIN usuarios u ON u.id = cam.creado_por'
            . $whereSql
            . ' ORDER BY cam.actualizado_en DESC, cam.id DESC LIMIT ? OFFSET ?'
        );
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(count($params) + 1, $porPagina, PDO::PARAM_INT);
        $stmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['campanas' => $stmt->fetchAll(), 'total' => $total];
    }

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT cam.*, revu.nombre AS revision_usuario_nombre
             FROM campanas cam
             LEFT JOIN usuarios revu ON revu.id = cam.revision_usuario_id
             WHERE cam.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $campana = $stmt->fetch();

        return $campana ?: null;
    }

    /**
     * Normaliza y valida los datos del formulario. Devuelve el arreglo listo
     * para crear o actualizar, incluidas las variables detectadas.
     */
    public static function validarDatos(array $entrada): array
    {
        $nombre = trim((string) ($entrada['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 150) {
            throw new InvalidArgumentException('El nombre de la campaña es obligatorio y no debe exceder 150 caracteres.');
        }

        $mensaje = trim((string) ($entrada['mensaje'] ?? ''));
        $variables = RenderizadorMensajes::validar($mensaje);

        $filtros = [];
        foreach (['filtro_nombre' => 150, 'filtro_carrera' => 150, 'filtro_periodo' => 100] as $campo => $limite) {
            $valor = trim((string) ($entrada[$campo] ?? ''));
            if (mb_strlen($valor) > $limite) {
                throw new InvalidArgumentException("El filtro {$campo} excede {$limite} caracteres.");
            }
            $filtros[$campo] = $valor === '' ? null : $valor;
        }

        return array_merge($filtros, [
            'nombre' => $nombre,
            'mensaje' => $mensaje,
            'variables' => $variables,
            'solo_con_matricula' => !empty($entrada['solo_con_matricula']),
        ]);
    }

    public static function crear(array $datos, int $usuarioId): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO campanas
                (nombre, mensaje, variables, estado, filtro_nombre, filtro_carrera,
                 filtro_periodo, solo_con_matricula, creado_por)
             VALUES
                (:nombre, :mensaje, :variables, \'borrador\', :filtro_nombre, :filtro_carrera,
                 :filtro_periodo, :solo_con_matricula, :creado_por)'
        );
        $stmt->execute(self::parametrosEscritos($datos, $usuarioId));

        return (int) Database::connection()->lastInsertId();
    }

    /** Solo una campaña en borrador puede editarse. */
    public static function actualizar(int $id, array $datos): void
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        if ($campana['estado'] !== 'borrador') {
            throw new RuntimeException('Solo se puede editar una campaña en borrador.');
        }

        $stmt = Database::connection()->prepare(
            'UPDATE campanas
             SET nombre = :nombre, mensaje = :mensaje, variables = :variables,
                 filtro_nombre = :filtro_nombre, filtro_carrera = :filtro_carrera,
                 filtro_periodo = :filtro_periodo, solo_con_matricula = :solo_con_matricula
             WHERE id = :id AND estado = \'borrador\''
        );
        $params = self::parametrosEscritos($datos, null);
        unset($params['creado_por']);
        $params['id'] = $id;
        $stmt->execute($params);
    }

    /**
     * Materializa los destinatarios respetando filtros, exclusiones y
     * teléfonos duplicados. Deja la campaña en estado "en_revision".
     *
     * @return array{destinatarios:int, excluidos:int, duplicados:int}
     */
    public static function preparar(int $id): array
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        if (!in_array($campana['estado'], ['borrador', 'en_revision'], true)) {
            throw new RuntimeException('Solo se puede preparar una campaña en borrador o en revisión.');
        }

        // Revalida la plantilla: protege contra bases modificadas a mano.
        $variables = RenderizadorMensajes::validar((string) $campana['mensaje']);

        [$condiciones, $params] = self::condicionesSeleccion($campana);
        $baseWhere = ' WHERE ' . implode(' AND ', $condiciones);

        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT c.id, c.nombre, c.telefono_normalizado, c.matricula, c.carrera, c.periodo
             FROM contactos c'
            . $baseWhere .
            ' AND NOT EXISTS (
                SELECT 1 FROM exclusiones e
                WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
              )
             ORDER BY c.nombre ASC, c.id ASC'
        );
        $stmt->execute($params);
        $contactos = $stmt->fetchAll();

        $stmtExcluidos = $pdo->prepare(
            'SELECT COUNT(*) FROM contactos c' . $baseWhere .
            ' AND EXISTS (
                SELECT 1 FROM exclusiones e
                WHERE e.telefono_normalizado = c.telefono_normalizado AND e.activo = 1
              )'
        );
        $stmtExcluidos->execute($params);
        $excluidos = (int) $stmtExcluidos->fetchColumn();

        $destinatarios = [];
        $duplicados = 0;
        foreach ($contactos as $contacto) {
            $telefono = (string) $contacto['telefono_normalizado'];
            if (isset($destinatarios[$telefono])) {
                $duplicados++;
                continue;
            }
            $datos = [
                'nombre' => (string) $contacto['nombre'],
                'matricula' => $contacto['matricula'],
                'carrera' => $contacto['carrera'],
                'periodo' => $contacto['periodo'],
            ];
            $mensaje = RenderizadorMensajes::renderizar((string) $campana['mensaje'], $datos);
            if ($mensaje === '') {
                throw new RuntimeException(
                    'El mensaje quedó vacío para el contacto #' . $contacto['id']
                    . '. Ajusta la plantilla antes de continuar.'
                );
            }
            $destinatarios[$telefono] = [
                'telefono' => $telefono,
                'contacto_id' => (int) $contacto['id'],
                'nombre_contacto' => $datos['nombre'],
                'variables' => $datos,
                'mensaje' => $mensaje,
            ];
        }

        if ($destinatarios === []) {
            throw new RuntimeException(
                'No hay contactos disponibles con esos filtros y exclusiones. La campaña debe tener al menos un destinatario.'
            );
        }

        $pdo->beginTransaction();
        try {
            $limpiar = $pdo->prepare('DELETE FROM campana_destinatarios WHERE campana_id = :campana_id');
            $limpiar->execute(['campana_id' => $id]);

            $filas = array_values($destinatarios);
            foreach (array_chunk($filas, 200) as $grupo) {
                $placeholders = [];
                $valores = [];
                foreach ($grupo as $indice => $destinatario) {
                    $placeholders[] = '(:cid_' . $indice . ', :contacto_' . $indice . ', :telefono_' . $indice
                        . ', :nombre_' . $indice . ', :variables_' . $indice . ', :mensaje_' . $indice . ')';
                    $valores['cid_' . $indice] = $id;
                    $valores['contacto_' . $indice] = $destinatario['contacto_id'];
                    $valores['telefono_' . $indice] = $destinatario['telefono'];
                    $valores['nombre_' . $indice] = $destinatario['nombre_contacto'];
                    $valores['variables_' . $indice] = json_encode(
                        $destinatario['variables'],
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    );
                    $valores['mensaje_' . $indice] = $destinatario['mensaje'];
                }
                $insert = $pdo->prepare(
                    'INSERT INTO campana_destinatarios
                        (campana_id, contacto_id, telefono_normalizado, nombre_contacto, variables, mensaje_renderizado)
                     VALUES ' . implode(', ', $placeholders)
                );
                $insert->execute($valores);
            }

            $actualizar = $pdo->prepare(
                'UPDATE campanas
                 SET estado = \'en_revision\',
                     variables = :variables,
                     total_destinatarios = :total,
                     total_excluidos = :excluidos,
                     total_duplicados_omitidos = :duplicados,
                     revision_hash = NULL,
                     revision_usuario_id = NULL,
                     revision_en = NULL
                 WHERE id = :id'
            );
            $actualizar->execute([
                'id' => $id,
                'variables' => json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'total' => count($destinatarios),
                'excluidos' => $excluidos,
                'duplicados' => $duplicados,
            ]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'destinatarios' => count($destinatarios),
            'excluidos' => $excluidos,
            'duplicados' => $duplicados,
        ];
    }

    /**
     * Sella la revisión humana de la lista materializada de destinatarios.
     *
     * Solo tiene sentido en 'en_revision': es la pantalla donde se ven los
     * ejemplos ya renderizados. Devuelve la huella sellada.
     */
    public static function registrarRevision(int $id, int $usuarioId): string
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        if ($campana['estado'] !== 'en_revision') {
            throw new RuntimeException(
                'Solo se puede confirmar la revisión de una campaña en revisión.'
            );
        }

        $sello = CampanaDestinatario::selloPoblacion($id);
        if ($sello === null) {
            throw new RuntimeException('La campaña no tiene destinatarios que revisar.');
        }

        $stmt = Database::connection()->prepare(
            'UPDATE campanas
             SET revision_hash = :sello, revision_usuario_id = :usuario, revision_en = CURRENT_TIMESTAMP
             WHERE id = :id AND estado = \'en_revision\''
        );
        $stmt->execute(['sello' => $sello, 'usuario' => $usuarioId, 'id' => $id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('La campaña cambió de estado mientras se guardaba la revisión.');
        }

        return $sello;
    }

    /**
     * Estado del sello: 'al_dia', 'pendiente' (nunca revisada) o 'obsoleta'
     * (la lista materializada ya no es la que se revisó).
     */
    public static function estadoRevision(int $id): string
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        $guardado = $campana['revision_hash'] ?? null;
        if ($guardado === null) {
            return 'pendiente';
        }
        $actual = CampanaDestinatario::selloPoblacion($id);

        return $actual !== null && hash_equals((string) $guardado, $actual) ? 'al_dia' : 'obsoleta';
    }

    /**
     * Autorización explícita: solo administradores (comprobado en el
     * controlador) y solo campañas en revisión con destinatarios.
     *
     * $exigirRevision añade el candado de la Etapa 2: la persona que autoriza
     * debe haber confirmado la lista MATERIALIZADA, no un conteo. preparar()
     * reemplaza los destinatarios en 'en_revision', así que sin este sello una
     * conversión aspirante→contacto entre "preparar" y "autorizar" cambiaría a
     * quién se escribe sin que nadie lo volviera a revisar.
     *
     * El default es false para no cambiar el contrato de las llamadas ya
     * verificadas; toda ruta web pasa true.
     */
    public static function autorizar(int $id, int $usuarioId, ?string $nota, bool $exigirRevision = false): void
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        if ($campana['estado'] !== 'en_revision') {
            throw new RuntimeException('Solo se puede autorizar una campaña en revisión.');
        }
        if ((int) $campana['total_destinatarios'] < 1) {
            throw new RuntimeException('La campaña no tiene destinatarios preparados.');
        }

        if ($exigirRevision) {
            $actual = CampanaDestinatario::selloPoblacion($id);
            $revisada = $campana['revision_hash'] ?? null;
            if ($revisada === null || $actual === null) {
                throw new RuntimeException(
                    'Hay que confirmar la revisión de la lista de destinatarios antes de autorizar el envío.'
                );
            }
            if (!hash_equals((string) $revisada, $actual)) {
                throw new RuntimeException(
                    'La lista de destinatarios cambió desde que se revisó. Vuelva a revisarla antes de autorizar.'
                );
            }
        }

        $stmt = Database::connection()->prepare(
            'UPDATE campanas
             SET estado = \'autorizada\',
                 autorizado_por = :usuario_id,
                 autorizado_en = CURRENT_TIMESTAMP,
                 nota_autorizacion = :nota
             WHERE id = :id AND estado = \'en_revision\''
        );
        $stmt->execute(['id' => $id, 'usuario_id' => $usuarioId, 'nota' => $nota]);
    }

    /** Cancela en cualquier estado activo; los pendientes quedan omitidos. */
    public static function cancelar(int $id): bool
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT estado FROM campanas WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $estado = $stmt->fetchColumn();
        if (!in_array($estado, ['borrador', 'en_revision', 'autorizada', 'en_envio', 'pausada'], true)) {
            return false;
        }

        $pdo->beginTransaction();
        try {
            $marcar = $pdo->prepare(
                'UPDATE campana_destinatarios
                 SET estado = \'omitido\',
                     bloqueado_por = NULL,
                     bloqueado_en = NULL,
                     bloqueado_hasta = NULL
                 WHERE campana_id = :id AND estado = \'pendiente\''
            );
            $marcar->execute(['id' => $id]);
            $actualizar = $pdo->prepare(
                'UPDATE campanas
                 SET estado = \'cancelada\', finalizada_en = CURRENT_TIMESTAMP
                 WHERE id = :id'
            );
            $actualizar->execute(['id' => $id]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return true;
    }

    /** Pausa una campaña autorizada o en envío; el worker no reclamará más. */
    public static function pausar(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE campanas SET estado = \'pausada\'
             WHERE id = :id AND estado IN (\'autorizada\', \'en_envio\')'
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /** Reanuda una campaña pausada hacia la cola. */
    public static function reanudar(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE campanas SET estado = \'en_envio\'
             WHERE id = :id AND estado = \'pausada\'
               AND iniciada_en IS NOT NULL'
        );
        $stmt->execute(['id' => $id]);
        if ($stmt->rowCount() === 1) {
            return true;
        }

        $volver = Database::connection()->prepare(
            'UPDATE campanas SET estado = \'autorizada\'
             WHERE id = :id AND estado = \'pausada\''
        );
        $volver->execute(['id' => $id]);

        return $volver->rowCount() === 1;
    }

    /** Devuelve una campaña en revisión a borrador y descarta la selección. */
    public static function volverBorrador(int $id): void
    {
        $pdo = Database::connection();
        $campana = self::buscarPorId($id);
        if ($campana === null || $campana['estado'] !== 'en_revision') {
            throw new RuntimeException('Solo se puede devolver a borrador una campaña en revisión.');
        }

        $pdo->beginTransaction();
        try {
            $limpiar = $pdo->prepare('DELETE FROM campana_destinatarios WHERE campana_id = :id');
            $limpiar->execute(['id' => $id]);
            $actualizar = $pdo->prepare(
                'UPDATE campanas
                 SET estado = \'borrador\', total_destinatarios = 0,
                     total_excluidos = 0, total_duplicados_omitidos = 0,
                     revision_hash = NULL, revision_usuario_id = NULL, revision_en = NULL
                 WHERE id = :id'
            );
            $actualizar->execute(['id' => $id]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Solo se eliminan borradores y campañas canceladas. */
    public static function eliminar(int $id): void
    {
        $campana = self::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }
        if (!in_array($campana['estado'], ['borrador', 'cancelada'], true)) {
            throw new RuntimeException('Solo se pueden eliminar campañas en borrador o canceladas.');
        }

        $stmt = Database::connection()->prepare('DELETE FROM campanas WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    /** @return array{0: string[], 1: array<int, string>} */
    private static function condicionesSeleccion(array $campana): array
    {
        $condiciones = ['1 = 1'];
        $params = [];

        if (($campana['filtro_nombre'] ?? null) !== null) {
            $condiciones[] = 'c.nombre LIKE ?';
            $params[] = '%' . $campana['filtro_nombre'] . '%';
        }
        if (($campana['filtro_carrera'] ?? null) !== null) {
            $condiciones[] = 'c.carrera = ?';
            $params[] = $campana['filtro_carrera'];
        }
        if (($campana['filtro_periodo'] ?? null) !== null) {
            $condiciones[] = 'c.periodo = ?';
            $params[] = $campana['filtro_periodo'];
        }
        if ((int) $campana['solo_con_matricula'] === 1) {
            $condiciones[] = 'c.matricula IS NOT NULL AND c.matricula <> \'\'';
        }

        return [$condiciones, $params];
    }

    /** Conteo de campañas por estado para el dashboard. */
    public static function resumenEstados(): array
    {
        $stmt = Database::connection()->query(
            'SELECT estado, COUNT(*) AS cantidad FROM campanas GROUP BY estado'
        );
        $resumen = array_fill_keys(self::ESTADOS_LISTA, 0);
        foreach ($stmt->fetchAll() as $fila) {
            $resumen[$fila['estado']] = (int) $fila['cantidad'];
        }
        $resumen['total'] = array_sum($resumen);

        return $resumen;
    }

    /** Últimas campañas con progreso de envíos para el panel. */
    public static function recientes(int $limite = 5): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT cam.*, u.nombre AS autorizador_nombre,
                    (SELECT COUNT(*) FROM campana_destinatarios d
                      WHERE d.campana_id = cam.id AND d.estado = \'enviado\') AS enviados,
                    (SELECT COUNT(*) FROM campana_destinatarios d
                      WHERE d.campana_id = cam.id AND d.estado = \'fallido\') AS fallidos,
                    (SELECT SUM(d.incierto = 1) FROM campana_destinatarios d
                      WHERE d.campana_id = cam.id) AS inciertos
             FROM campanas cam
             LEFT JOIN usuarios u ON u.id = cam.autorizado_por
             ORDER BY cam.actualizado_en DESC, cam.id DESC
             LIMIT :limite'
        );
        $stmt->bindValue(':limite', max(1, $limite), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    private static function parametrosEscritos(array $datos, ?int $usuarioId): array
    {
        return [
            'nombre' => $datos['nombre'],
            'mensaje' => $datos['mensaje'],
            'variables' => json_encode($datos['variables'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'filtro_nombre' => $datos['filtro_nombre'],
            'filtro_carrera' => $datos['filtro_carrera'],
            'filtro_periodo' => $datos['filtro_periodo'],
            'solo_con_matricula' => $datos['solo_con_matricula'] ? 1 : 0,
            'creado_por' => $usuarioId,
        ];
    }
}
