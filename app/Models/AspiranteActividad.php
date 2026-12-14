<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use InvalidArgumentException;
use PDO;

/**
 * Bitácora append-only del seguimiento de un aspirante.
 *
 * La aplicación solo INSERTA y LEE: no existe método de actualización ni de
 * borrado a propósito, para que el historial no se pueda reescribir.
 *
 * `tipo` es VARCHAR y se valida aquí, siguiendo el precedente de
 * auditoria.accion VARCHAR(100): los verbos de actividad son lo que más crece y
 * añadir uno no debe exigir una migración.
 *
 * No se usa `auditoria` como historial visible porque es trazabilidad de
 * seguridad: entidad_id no tiene clave foránea y el detalle es JSON libre, con
 * lo que una cronología por aspirante sería frágil de consultar.
 */
final class AspiranteActividad
{
    public const ALTA = 'alta';
    public const NOTA = 'nota';
    public const LLAMADA = 'llamada';
    public const MENSAJE = 'mensaje';
    public const CAMBIO_ESTADO = 'cambio_estado';
    public const PROXIMA_ACCION = 'proxima_accion';
    public const AUTORIZACION_OTORGADA = 'autorizacion_otorgada';
    public const AUTORIZACION_REVOCADA = 'autorizacion_revocada';
    /** Reservada para la etapa de conversión; no se escribe todavía. */
    public const CONVERSION_CONTACTO = 'conversion_contacto';

    /**
     * Vocabulario permitido. «conversion_contacto» se declara para que la
     * siguiente etapa no tenga que ampliar el whitelist y cambiar el contrato al
     * mismo tiempo; ninguna pantalla la ofrece aún.
     */
    public const TIPOS = [
        self::ALTA,
        self::NOTA,
        self::LLAMADA,
        self::MENSAJE,
        self::CAMBIO_ESTADO,
        self::PROXIMA_ACCION,
        self::AUTORIZACION_OTORGADA,
        self::AUTORIZACION_REVOCADA,
        self::CONVERSION_CONTACTO,
    ];

    /** Las que el personal puede registrar desde el formulario de actividad. */
    public const TIPOS_MANUALES = [
        self::NOTA,
        self::LLAMADA,
        self::MENSAJE,
    ];

    public const ETIQUETAS = [
        self::ALTA => 'Alta del aspirante',
        self::NOTA => 'Nota',
        self::LLAMADA => 'Llamada',
        self::MENSAJE => 'Mensaje registrado',
        self::CAMBIO_ESTADO => 'Cambio de estado',
        self::PROXIMA_ACCION => 'Próxima acción',
        self::AUTORIZACION_OTORGADA => 'Autorización de WhatsApp otorgada',
        self::AUTORIZACION_REVOCADA => 'Autorización de WhatsApp revocada',
        self::CONVERSION_CONTACTO => 'Conversión a contacto',
    ];

    public static function registrar(
        int $aspiranteId,
        string $tipo,
        ?string $detalle = null,
        ?string $valorAnterior = null,
        ?string $valorNuevo = null,
        ?int $usuarioId = null
    ): int {
        if (!in_array($tipo, self::TIPOS, true)) {
            throw new InvalidArgumentException('El tipo de actividad no es válido.');
        }
        if ($detalle !== null && mb_strlen($detalle) > 500) {
            $detalle = mb_substr($detalle, 0, 500);
        }

        $stmt = Database::connection()->prepare(
            'INSERT INTO aspirante_actividades
                (aspirante_id, tipo, detalle, valor_anterior, valor_nuevo, creado_por)
             VALUES
                (:aspirante_id, :tipo, :detalle, :valor_anterior, :valor_nuevo, :creado_por)'
        );
        $stmt->execute([
            'aspirante_id' => $aspiranteId,
            'tipo' => $tipo,
            'detalle' => $detalle === '' ? null : $detalle,
            'valor_anterior' => $valorAnterior,
            'valor_nuevo' => $valorNuevo,
            'creado_por' => $usuarioId,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Línea temporal del aspirante, más reciente primero.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function porAspirante(int $aspiranteId, int $limite = 100): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT act.*, u.nombre AS usuario_nombre
             FROM aspirante_actividades act
             LEFT JOIN usuarios u ON u.id = act.creado_por
             WHERE act.aspirante_id = :aspirante_id
             ORDER BY act.creado_en DESC, act.id DESC
             LIMIT :limite'
        );
        $stmt->bindValue(':aspirante_id', $aspiranteId, PDO::PARAM_INT);
        $stmt->bindValue(':limite', max(1, min(500, $limite)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
