<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

/**
 * Aspirantes: personas interesadas en ingresar.
 *
 * Viven separados de `contactos` por una razón verificada en el código:
 * Campana::preparar() selecciona `FROM contactos` y, sin filtros, la condición
 * base es `1 = 1`. Cualquier fila añadida a `contactos` entraría automáticamente
 * en el universo de las campañas de alumnos.
 */
final class Aspirante
{
    public const ESTADOS = [
        'nuevo',
        'contactado',
        'interesado',
        'pendiente_seguimiento',
        'inscrito',
        'no_interesado',
    ];

    public const AUTORIZACIONES = ['no_autorizado', 'autorizado', 'revocada'];

    public const MEDIOS_AUTORIZACION = ['verbal', 'escrito', 'sistema'];

    /** Estados que cierran el ciclo: ya no se espera gestión comercial con ellos. */
    public const ESTADOS_TERMINALES = ['inscrito', 'no_interesado'];

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.*,
                    creounombre.nombre AS creado_por_nombre,
                    autusuario.nombre AS autorizacion_usuario_nombre,
                    c.nombre AS contacto_nombre,
                    c.telefono_normalizado AS contacto_telefono
             FROM aspirantes a
             LEFT JOIN usuarios creounombre ON creounombre.id = a.creado_por
             LEFT JOIN usuarios autusuario ON autusuario.id = a.autorizacion_usuario_id
             LEFT JOIN contactos c ON c.id = a.contacto_id
             WHERE a.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $aspirante = $stmt->fetch();

        return $aspirante ?: null;
    }

    /**
     * Vincula el aspirante con un contacto existente o recién creado.
     *
     * Check-and-set sobre contacto_id IS NULL: convertir dos veces no produce
     * dos contactos ni dos sellos, y dos solicitudes concurrentes no dejan al
     * aspirante apuntando a filas distintas.
     */
    public static function vincularContacto(int $aspiranteId, int $contactoId): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE aspirantes
             SET contacto_id = :contacto_id, convertido_en = CURRENT_TIMESTAMP
             WHERE id = :id AND contacto_id IS NULL'
        );
        $stmt->execute(['contacto_id' => $contactoId, 'id' => $aspiranteId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Aspirante que ya tiene ocupado ese contacto, si lo hay.
     *
     * Es la contraparte del UNIQUE: el segundo aspirante que intente enlazarse al
     * mismo contacto debe recibir un aviso con el dueño actual, no un error de
     * clave duplicada.
     */
    public static function ocupanteDeContacto(int $contactoId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, nombre, creado_en FROM aspirantes WHERE contacto_id = :contacto_id LIMIT 1'
        );
        $stmt->execute(['contacto_id' => $contactoId]);
        $ocupante = $stmt->fetch();

        return $ocupante ?: null;
    }

    /**
     * Listado con búsqueda libre y filtros combinables.
     *
     * El filtro por carrera usa EXISTS en lugar de JOIN para no multiplicar filas
     * ni desalinear la paginación, igual que Contacto::listar() hace con
     * `exclusiones`.
     *
     * @return array{aspirantes: array, total: int}
     */
    public static function listar(
        string $busqueda,
        string $estado,
        ?int $carreraId,
        int $pagina,
        int $porPagina = 25,
        ?int $soloPendientesDe = null
    ): array {
        $where = [];
        $params = [];

        if ($busqueda !== '') {
            $where[] = '(a.nombre LIKE ? OR a.telefono_original LIKE ?
                          OR a.telefono_normalizado LIKE ? OR a.escuela_procedencia LIKE ?)';
            $like = '%' . $busqueda . '%';
            array_push($params, $like, $like, $like, $like);
        }

        if ($estado === 'pendientes_hoy') {
            $where[] = "a.estado = 'pendiente_seguimiento'
                        AND a.proxima_accion_at IS NOT NULL
                        AND a.proxima_accion_at <= CURRENT_TIMESTAMP";
        } elseif ($estado !== '' && in_array($estado, self::ESTADOS, true)) {
            $where[] = 'a.estado = ?';
            $params[] = $estado;
        }

        if ($carreraId !== null) {
            $where[] = 'EXISTS (
                SELECT 1 FROM aspirante_carreras ac
                WHERE ac.aspirante_id = a.id AND ac.carrera_id = ?
            )';
            $params[] = $carreraId;
        }

        if ($soloPendientesDe !== null) {
            $where[] = 'a.creado_por = ?';
            $params[] = $soloPendientesDe;
        }

        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $pdo = Database::connection();

        $count = $pdo->prepare('SELECT COUNT(*) FROM aspirantes a' . $whereSql);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $pagina = max(1, $pagina);
        $porPagina = max(1, min(100, $porPagina));
        $stmt = $pdo->prepare(
            'SELECT a.*, u.nombre AS creado_por_nombre,
                    EXISTS (
                        SELECT 1 FROM aspirantes b
                        WHERE b.marca_captura = a.marca_captura AND b.id <> a.id
                    ) AS tiene_gemelo
             FROM aspirantes a
             LEFT JOIN usuarios u ON u.id = a.creado_por'
            . $whereSql
            . ' ORDER BY a.creado_en DESC, a.id DESC LIMIT ? OFFSET ?'
        );
        $position = 0;
        foreach ($params as $valor) {
            $stmt->bindValue(++$position, $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(++$position, $porPagina, PDO::PARAM_INT);
        $stmt->bindValue(++$position, ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $stmt->execute();

        return ['aspirantes' => $stmt->fetchAll(), 'total' => $total];
    }

    /**
     * Registra el aspirante. `autorizacion_whatsapp` queda en su default
     * ('no_autorizado'): el alta nunca otorga permiso de mensajería.
     */
    public static function crear(array $datos, ?int $usuarioId): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO aspirantes
                (nombre, escuela_procedencia, telefono_original, telefono_normalizado,
                 marca_captura, estado, proxima_accion_at, creado_por)
             VALUES
                (:nombre, :escuela_procedencia, :telefono_original, :telefono_normalizado,
                 :marca_captura, :estado, :proxima_accion_at, :creado_por)'
        );
        $stmt->execute([
            'nombre' => $datos['nombre'],
            'escuela_procedencia' => $datos['escuela_procedencia'],
            'telefono_original' => $datos['telefono_original'],
            'telefono_normalizado' => $datos['telefono_normalizado'],
            'marca_captura' => $datos['marca_captura'],
            'estado' => $datos['estado'] ?? 'nuevo',
            'proxima_accion_at' => $datos['proxima_accion_at'] ?? null,
            'creado_por' => $usuarioId,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Cambio de estado con CAS: solo prospera si el estado sigue siendo el que
     * el usuario veía. Evita que dos personas que atienden el mismo formulario
     * se pisen la decisión.
     */
    public static function cambiarEstado(int $id, string $estadoEsperado, string $estadoNuevo): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE aspirantes SET estado = :nuevo
             WHERE id = :id AND estado = :esperado'
        );
        $stmt->execute([
            'id' => $id,
            'nuevo' => $estadoNuevo,
            'esperado' => $estadoEsperado,
        ]);

        return $stmt->rowCount() === 1;
    }

    public static function actualizarProximaAccion(int $id, ?string $fechaHora): int
    {
        $stmt = Database::connection()->prepare(
            'UPDATE aspirantes SET proxima_accion_at = :fecha WHERE id = :id'
        );
        $stmt->bindValue(':fecha', $fechaHora, $fechaHora === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * Fija el consentimiento. `valorAnterior` obliga a coincidir con lo guardado,
     * de modo que dos autorizaciones simultáneas no borren la primera evidencia.
     */
    public static function cambiarAutorizacion(
        int $id,
        string $valorEsperado,
        string $valorNuevo,
        ?string $medio,
        int $usuarioId
    ): bool {
        $stmt = Database::connection()->prepare(
            'UPDATE aspirantes
             SET autorizacion_whatsapp = :nuevo,
                 autorizacion_fecha = CURRENT_TIMESTAMP,
                 autorizacion_medio = :medio,
                 autorizacion_usuario_id = :usuario
             WHERE id = :id AND autorizacion_whatsapp = :esperado'
        );
        $stmt->execute([
            'id' => $id,
            'nuevo' => $valorNuevo,
            'esperado' => $valorEsperado,
            'medio' => $valorNuevo === 'autorizado' ? $medio : null,
            'usuario' => $usuarioId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Coincidencias por huella de captura. Se busca por `marca_captura` y, si la
     * huella no coincide (por ejemplo nombre escrito de otra forma), también por
     * teléfono, que es el dato que realmente distingue a una persona.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function posiblesDuplicados(string $marcaCaptura, string $telefonoNormalizado, ?int $omitirId = null): array
    {
        $sql = 'SELECT id, nombre, telefono_original, telefono_normalizado, escuela_procedencia,
                       estado, marca_captura, creado_en
                FROM aspirantes
                WHERE (marca_captura = :marca OR telefono_normalizado = :telefono)';
        $params = ['marca' => $marcaCaptura, 'telefono' => $telefonoNormalizado];

        if ($omitirId !== null) {
            $sql .= ' AND id <> :omitir_id';
            $params['omitir_id'] = $omitirId;
        }
        $sql .= ' ORDER BY creado_en DESC LIMIT 10';

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** Conteo de aspirantes que ya comparten la huella exacta. */
    public static function contarPorMarca(string $marcaCaptura, ?int $omitirId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM aspirantes WHERE marca_captura = :marca';
        $params = ['marca' => $marcaCaptura];
        if ($omitirId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $omitirId;
        }
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** Indicadores del listado. Todos los números salen de la base. */
    public static function resumen(int $dias = 30): array
    {
        $stmt = Database::connection()->query(
            "SELECT COUNT(*) AS total,
                    SUM(creado_en >= CURRENT_TIMESTAMP - INTERVAL 1 DAY) AS hoy,
                    SUM(creado_en >= CURRENT_TIMESTAMP - INTERVAL {$dias} DAY) AS periodo,
                    SUM(autorizacion_whatsapp = 'autorizado') AS autorizados,
                    SUM(estado = 'pendiente_seguimiento'
                        AND proxima_accion_at IS NOT NULL
                        AND proxima_accion_at <= CURRENT_TIMESTAMP) AS pendientes_hoy,
                    SUM(estado = 'inscrito') AS inscritos,
                    SUM(estado = 'no_interesado') AS no_interesados,
                    SUM(contacto_id IS NOT NULL) AS convertidos
             FROM aspirantes"
        );
        $fila = $stmt->fetch() ?: [];
        $resumen = [];
        foreach (['total', 'hoy', 'periodo', 'autorizados', 'pendientes_hoy', 'inscritos', 'no_interesados', 'convertidos'] as $clave) {
            $resumen[$clave] = (int) ($fila[$clave] ?? 0);
        }

        return $resumen;
    }

    /**
     * Carreras más marcadas en el periodo. Sirve para saber qué interés despierta
     * la captación sin necesidad de un reporte aparte.
     *
     * @return array<int, array{nombre: string, cantidad: int}>
     */
    public static function topCarreras(int $dias = 30, int $limite = 5): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT c.nombre, COUNT(*) AS cantidad
             FROM aspirante_carreras ac
             JOIN carreras c ON c.id = ac.carrera_id
             JOIN aspirantes a ON a.id = ac.aspirante_id
             WHERE a.creado_en >= CURRENT_TIMESTAMP - INTERVAL :dias DAY
             GROUP BY c.id, c.nombre
             ORDER BY cantidad DESC, c.nombre ASC
             LIMIT :limite"
        );
        $stmt->bindValue(':dias', max(1, $dias), PDO::PARAM_INT);
        $stmt->bindValue(':limite', max(1, min(20, $limite)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
