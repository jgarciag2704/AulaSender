<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use InvalidArgumentException;
use Throwable;

/**
 * Captura de aspirantes: valida, normaliza, advierte de duplicados y escribe la
 * alta junto con sus carreras y su actividad inicial en una sola transacción.
 *
 * Regla de duplicados (del documento de arquitectura): una misma persona puede
 * presentarse dos veces, pero compartir teléfono no es prueba de duplicado
 * (familias, dos candidatos con el mismo número de contacto). Por eso:
 *   - coincidencia de huella exacta (nombre + teléfono) -> requiere confirmación
 *   - solo mismo teléfono                                    -> se guarda y se deja constancia
 */
final class AspiranteRegistro
{
    private const MAX_NOMBRE = 150;
    private const MAX_TELEFONO = 64;
    private const MAX_ESCUELA = 150;

    /**
     * Normaliza la entrada cruda del formulario.
     *
     * @param array<string, mixed> $entrada
     * @return array<string, mixed> Datos listos para Aspirante::crear()
     */
    public function preparar(array $entrada): array
    {
        $nombre = trim((string) ($entrada['nombre'] ?? ''));
        if ($nombre === '') {
            throw new InvalidArgumentException('El nombre del aspirante es obligatorio.');
        }
        if (mb_strlen($nombre) > self::MAX_NOMBRE) {
            throw new InvalidArgumentException("El nombre no debe exceder " . self::MAX_NOMBRE . ' caracteres.');
        }

        $telefonoOriginal = trim((string) ($entrada['telefono_original'] ?? ''));
        if ($telefonoOriginal === '') {
            throw new InvalidArgumentException('El teléfono es obligatorio.');
        }
        if (mb_strlen($telefonoOriginal) > self::MAX_TELEFONO) {
            throw new InvalidArgumentException('El teléfono no debe exceder 64 caracteres.');
        }
        // Espacios, guiones y paréntesis no importan; un número inválido sí se rechaza.
        $telefonoNormalizado = (new TelefonoNormalizer())->normalizar($telefonoOriginal);

        $escuela = trim((string) ($entrada['escuela_procedencia'] ?? ''));
        if (mb_strlen($escuela) > self::MAX_ESCUELA) {
            throw new InvalidArgumentException(
                'La escuela de procedencia no debe exceder ' . self::MAX_ESCUELA . ' caracteres.'
            );
        }

        $estado = trim((string) ($entrada['estado'] ?? 'nuevo'));
        if ($estado === '') {
            $estado = 'nuevo';
        }
        if (!in_array($estado, Aspirante::ESTADOS, true)) {
            throw new InvalidArgumentException('El estado seleccionado no es válido.');
        }

        return [
            'nombre' => $nombre,
            'escuela_procedencia' => $escuela === '' ? null : $escuela,
            'telefono_original' => $telefonoOriginal,
            'telefono_normalizado' => $telefonoNormalizado,
            'marca_captura' => MarcaCaptura::generar($nombre, $telefonoNormalizado),
            'estado' => $estado,
            'proxima_accion_at' => self::fechaHoraValida($entrada['proxima_accion'] ?? null),
            'carreras' => Carrera::validarSeleccion($entrada['carreras'] ?? []),
        ];
    }

    /**
     * Posibles duplicados, separados por fuerza de evidencia.
     *
     * @param array<string, mixed> $datos Salida de preparar()
     * @return array{mismos: array, mismo_telefono: array, bloqueante: bool}
     */
    public function duplicados(array $datos, ?int $omitirId = null): array
    {
        $coincidencias = Aspirante::posiblesDuplicados(
            (string) $datos['marca_captura'],
            (string) $datos['telefono_normalizado'],
            $omitirId
        );

        $mismos = [];
        $mismoTelefono = [];
        foreach ($coincidencias as $coincidencia) {
            if ((string) $coincidencia['marca_captura'] === (string) $datos['marca_captura']) {
                $mismos[] = $coincidencia;
            } else {
                $mismoTelefono[] = $coincidencia;
            }
        }

        return [
            'mismos' => $mismos,
            'mismo_telefono' => $mismoTelefono,
            // Solo la huella exacta se bloquea hasta confirmar.
            'bloqueante' => $mismos !== [],
        ];
    }

    /**
     * Escribe aspirante + carreras + actividad de alta + auditoría.
     *
     * @param array<string, mixed> $datos
     * @param array{mismos: array, mismo_telefono: array} $duplicados
     */
    public function registrar(
        array $datos,
        array $duplicados,
        int $usuarioId,
        bool $reconoceDuplicado
    ): int {
        if ($duplicados['bloqueante'] && !$reconoceDuplicado) {
            throw new InvalidArgumentException(
                'Ya existe un aspirante con el mismo nombre y teléfono. '
                . 'Revisa los registros mostrados y confirma si se trata de otra persona.'
            );
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $aspiranteId = Aspirante::crear([
                'nombre' => $datos['nombre'],
                'escuela_procedencia' => $datos['escuela_procedencia'],
                'telefono_original' => $datos['telefono_original'],
                'telefono_normalizado' => $datos['telefono_normalizado'],
                'marca_captura' => $datos['marca_captura'],
                'estado' => $datos['estado'],
                'proxima_accion_at' => $datos['proxima_accion_at'],
            ], $usuarioId);

            AspiranteCarrera::reemplazar($aspiranteId, $datos['carreras']);

            $detalle = self::detalleDeAlta($datos, $duplicados);
            AspiranteActividad::registrar(
                $aspiranteId,
                AspiranteActividad::ALTA,
                $detalle,
                null,
                (string) $datos['estado'],
                $usuarioId
            );

            Auditoria::registrar($usuarioId, 'aspirante_registrado', 'aspirantes', $aspiranteId, [
                'nombre' => $datos['nombre'],
                'telefono' => $datos['telefono_normalizado'],
                'carreras' => count($datos['carreras']),
                'posible_duplicado' => $duplicados['mismos'] !== [] || $duplicados['mismo_telefono'] !== [],
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return $aspiranteId;
    }

    /**
     * Nota inicial del historial. Incluye las carreras y, si aplica, la advertencia
     * de duplicado con los ids relacionados: así la constancia queda en el
     * expediente del aspirante y no solo en la auditoría.
     */
    private static function detalleDeAlta(array $datos, array $duplicados): string
    {
        $partes = [];
        if ($datos['carreras'] !== []) {
            $nombres = Carrera::listar();
            $porId = [];
            foreach ($nombres as $carrera) {
                $porId[(int) $carrera['id']] = $carrera['nombre'];
            }
            $seleccion = array_map(static fn (int $id): string => $porId[$id] ?? ('#' . $id), $datos['carreras']);
            $partes[] = 'Carreras: ' . implode(', ', $seleccion) . '.';
        } else {
            $partes[] = 'Sin carreras marcadas.';
        }

        if ($duplicados['mismos'] !== []) {
            $ids = implode(', ', array_map(static fn (array $r): string => '#' . $r['id'], $duplicados['mismos']));
            $partes[] = "Posible duplicado del aspirante {$ids} (mismo nombre y teléfono); "
                . 'se confirmó que se registra por separado.';
        } elseif ($duplicados['mismo_telefono'] !== []) {
            $ids = implode(', ', array_map(static fn (array $r): string => '#' . $r['id'], $duplicados['mismo_telefono']));
            $partes[] = "Comparte teléfono con el aspirante {$ids}.";
        }

        return implode(' ', $partes);
    }

    /**
     * Acepta «2026-12-20» o «2026-12-20T14:30» (datetime-local) y lo devuelve en
     * formato de MySQL. Un valor ilegible se rechaza en lugar de guardarse vacío,
     * porque una fecha mal capturada significa un seguimiento perdido.
     */
    public static function fechaHoraValida(mixed $valor): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '') {
            return null;
        }

        $valor = str_replace('T', ' ', $valor);
        $formatos = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'];
        foreach ($formatos as $formato) {
            $fecha = \DateTime::createFromFormat($formato, $valor);
            $errores = \DateTime::getLastErrors();
            if ($fecha instanceof \DateTime && ($errores['warning_count'] ?? 0) === 0 && ($errores['error_count'] ?? 0) === 0) {
                if ($formato === 'Y-m-d') {
                    $fecha->setTime(9, 0);
                }
                return $fecha->format('Y-m-d H:i:s');
            }
        }

        throw new InvalidArgumentException(
            'La fecha de próxima acción debe ser AAAA-MM-DD o AAAA-MM-DDTHH:MM.'
        );
    }
}
