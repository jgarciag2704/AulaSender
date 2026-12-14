<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Conversión de un aspirante a contacto.
 *
 * Reglas (decisiones de la Etapa 2):
 *   1. Solo desde estado 'inscrito', y siempre por acción manual explícita.
 *      Nada se convierte solo: no hay scheduler ni ganchos automáticos.
 *   2. La hace el operador que lo sabe, con nota obligatoria y auditoría.
 *   3. Si el teléfono ya existe en contactos, se VINCULA; no se crea un
 *      duplicado. La deduplicación aprovecha los helpers existentes.
 *   4. El vínculo es 1:1. Si otro aspirante ya ocupa ese contacto, se avisa y
 *      no se enlaza (decisión de negocio, no un error de base de datos).
 *
 * Al crear el contacto se dejan `matricula`, `periodo` y `carrera` vacíos a
 * propósito: `contactos.carrera` designa la carrera del alumno, y un aspirante
 * tiene N intereses, no una carrera. Rellenarlos con la primera marcaría datos
 * falsos en las campañas de fichas escolares.
 */
final class AspiranteConversion
{
    /**
     * Analiza qué pasaría si se convierte a este aspirante, sin escribir nada.
     *
     * @return array{estado:string, contacto_id:?int, ocupante:?array, candidatos:array, excluido:bool, resuelto:bool}
     */
    public function analizar(int $aspiranteId): array
    {
        $aspirante = $this->debeExistir($aspiranteId);
        $telefono = (string) $aspirante['telefono_normalizado'];

        if ((int) ($aspirante['contacto_id'] ?? 0) > 0) {
            return [
                'estado' => 'ya_convertido',
                'contacto_id' => (int) $aspirante['contacto_id'],
                'ocupante' => null,
                'contacto_ocupado' => null,
                'candidatos' => [],
                'excluido' => false,
                'resuelto' => true,
            ];
        }

        $coincidencias = Contacto::coincidenciasPorTelefonos([$telefono])[$telefono] ?? [];
        $libres = [];
        $ocupante = null;
        $contactoOcupado = null;
        foreach ($coincidencias as $contacto) {
            $dueño = Aspirante::ocupanteDeContacto((int) $contacto['id']);
            if ($dueño !== null && (int) $dueño['id'] !== $aspiranteId) {
                // Hay que recordar CUAL contacto está ocupado: sin esto, el aviso
                // diria «el contacto #0» porque queda fuera de la lista de libres.
                $ocupante = $dueño;
                $contactoOcupado = $contacto;
                continue;
            }
            $libres[] = $contacto;
        }

        return [
            'estado' => $libres === [] ? 'nuevo' : 'vincular',
            'contacto_id' => null,
            'ocupante' => $ocupante,
            'contacto_ocupado' => $contactoOcupado,
            'candidatos' => $libres,
            'excluido' => Exclusion::telefonosActivos([$telefono]) !== [],
            'resuelto' => $ocupante === null && count($libres) <= 1,
        ];
    }

    /**
     * Ejecuta la conversión. Todo lo que escribe va en una sola transacción:
     * no puede quedar un contacto huérfano si el vínculo falla después.
     *
     * @return array{contacto_id:int, modo:string, mensaje:string}
     */
    public function convertir(int $aspiranteId, int $usuarioId, ?string $nota): array
    {
        $aspirante = $this->debeExistir($aspiranteId);

        if ($aspirante['estado'] !== 'inscrito') {
            throw new InvalidArgumentException(
                'Solo se puede convertir a contacto un aspirante con estado «Inscrito». '
                . 'Ahora mismo está en «' . $aspirante['estado'] . '».'
            );
        }
        if ((int) ($aspirante['contacto_id'] ?? 0) > 0) {
            throw new RuntimeException(
                'Este aspirante ya está vinculado al contacto #' . (int) $aspirante['contacto_id'] . '.'
            );
        }
        $nota = trim((string) ($nota ?? ''));
        if ($nota === '') {
            throw new InvalidArgumentException(
                'Indique en la nota cómo se confirmó la inscripción (fuente y fecha).'
            );
        }
        if (mb_strlen($nota) > 500) {
            throw new InvalidArgumentException('La nota no debe exceder 500 caracteres.');
        }

        $plan = $this->analizar($aspiranteId);
        if ($plan['ocupante'] !== null) {
            throw new RuntimeException(sprintf(
                'El contacto #%d ya pertenece al aspirante #%d (%s). Resuelva primero ese duplicado: '
                . 'un contacto no puede quedar vinculado a dos aspirantes.',
                (int) ($plan['contacto_ocupado']['id'] ?? 0),
                (int) $plan['ocupante']['id'],
                (string) $plan['ocupante']['nombre']
            ));
        }
        if (count($plan['candidatos']) > 1) {
            $ids = implode(', ', array_map(static fn (array $c): string => '#' . $c['id'], $plan['candidatos']));
            throw new RuntimeException(
                'Hay varios contactos con ese mismo teléfono (' . $ids . ') y ninguno está reclamado. '
                . 'Dedúpquelos en Contactos antes de convertir; adivinar cuál es la persona correcta '
                . 'mezclaría dos expedientes.'
            );
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            if ($plan['estado'] === 'vincular') {
                $contactoId = (int) $plan['candidatos'][0]['id'];
                $modo = 'vinculado';
                $mensaje = 'Se enlazó al contacto existente #' . $contactoId . '; no se creó un duplicado.';
            } else {
                $contactoId = Contacto::crear([
                    'nombre' => (string) $aspirante['nombre'],
                    'telefono_original' => (string) $aspirante['telefono_original'],
                    'telefono_normalizado' => (string) $aspirante['telefono_normalizado'],
                    'matricula' => null,
                    'carrera' => null,
                    'periodo' => null,
                ], FuenteContacto::idRegistroManual(), $usuarioId);
                $modo = 'creado';
                $mensaje = 'Se creó el contacto #' . $contactoId . ' a partir del aspirante.';
            }

            if (!Aspirante::vincularContacto($aspiranteId, $contactoId)) {
                // Alguien convirtió el mismo aspirante mientras se guardaba.
                throw new RuntimeException(
                    'El aspirante se convirtió mientras se guardaba. Recargue para ver el contacto actual.'
                );
            }

            $carreras = array_column(AspiranteCarrera::porAspirante($aspiranteId), 'nombre');
            AspiranteActividad::registrar(
                $aspiranteId,
                AspiranteActividad::CONVERSION_CONTACTO,
                $nota . ' ' . $mensaje . ($carreras === [] ? '' : ' Carreras de interés: ' . implode(', ', $carreras) . '.'),
                null,
                (string) $contactoId,
                $usuarioId
            );

            Auditoria::registrar($usuarioId, 'aspirante_convertido', 'aspirantes', $aspiranteId, [
                'contacto_id' => $contactoId,
                'modo' => $modo,
                'telefono' => (string) $aspirante['telefono_normalizado'],
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return ['contacto_id' => $contactoId, 'modo' => $modo, 'mensaje' => $mensaje];
    }

    private function debeExistir(int $aspiranteId): array
    {
        $aspirante = Aspirante::buscarPorId($aspiranteId);
        if ($aspirante === null) {
            throw new RuntimeException('No se encontró al aspirante.');
        }

        return $aspirante;
    }
}
