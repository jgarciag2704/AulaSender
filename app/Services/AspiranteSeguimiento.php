<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Seguimiento manual del aspirante: actividades, cambio de estado, próxima acción
 * y consentimiento de WhatsApp.
 *
 * Escrita aparte del alta porque el consentimiento es una decisión independiente:
 * ningún estado comercial (tampoco «interesado») autoriza a mensajear a alguien,
 * y la autorización debe poder otorgarse o retirarse sin tocar el estado.
 */
final class AspiranteSeguimiento
{
    /**
     * Actividad libre (nota, llamada, mensaje). Opcionalmente reprograma la
     * próxima acción en el mismo gesto, que es como se usa en un estand.
     *
     * @param array<string, mixed> $entrada
     */
    public function registrarActividad(
        int $aspiranteId,
        string $tipo,
        ?string $detalle,
        mixed $proximaAccion,
        int $usuarioId
    ): void {
        $aspirante = $this->debeExistir($aspiranteId);

        if (!in_array($tipo, AspiranteActividad::TIPOS_MANUALES, true)) {
            throw new InvalidArgumentException('El tipo de actividad no está disponible.');
        }
        $detalle = trim((string) ($detalle ?? ''));
        if ($detalle === '') {
            throw new InvalidArgumentException('Describe brevemente la actividad registrada.');
        }
        if (mb_strlen($detalle) > 500) {
            throw new InvalidArgumentException('El detalle no debe exceder 500 caracteres.');
        }

        $nuevaFecha = AspiranteRegistro::fechaHoraValida($proximaAccion);

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            AspiranteActividad::registrar($aspiranteId, $tipo, $detalle, null, null, $usuarioId);

            if ($nuevaFecha !== null && $nuevaFecha !== $aspirante['proxima_accion_at']) {
                Aspirante::actualizarProximaAccion($aspiranteId, $nuevaFecha);
                AspiranteActividad::registrar(
                    $aspiranteId,
                    AspiranteActividad::PROXIMA_ACCION,
                    'Programada al registrar la actividad.',
                    $aspirante['proxima_accion_at'],
                    $nuevaFecha,
                    $usuarioId
                );
            }

            Auditoria::registrar($usuarioId, 'aspirante_actividad_registrada', 'aspirantes', $aspiranteId, [
                'tipo' => $tipo,
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Cambio de estado con verificación optimista. */
    public function cambiarEstado(int $aspiranteId, string $estadoNuevo, ?string $nota, int $usuarioId): void
    {
        $aspirante = $this->debeExistir($aspiranteId);

        if (!in_array($estadoNuevo, Aspirante::ESTADOS, true)) {
            throw new InvalidArgumentException('El estado seleccionado no es válido.');
        }
        if ($estadoNuevo === $aspirante['estado']) {
            throw new InvalidArgumentException('El aspirante ya está en ese estado.');
        }
        $nota = trim((string) ($nota ?? ''));
        if ($nota === '' && in_array($estadoNuevo, Aspirante::ESTADOS_TERMINALES, true)) {
            throw new InvalidArgumentException(
                'Indica el motivo en la nota: un aspirante inscrito o no interesado cierra su seguimiento.'
            );
        }
        if (mb_strlen($nota) > 500) {
            throw new InvalidArgumentException('La nota no debe exceder 500 caracteres.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $aplicado = Aspirante::cambiarEstado($aspiranteId, (string) $aspirante['estado'], $estadoNuevo);
            if (!$aplicado) {
                // Alguien más cambió el estado mientras se veía la pantalla.
                throw new RuntimeException(
                    'El estado cambió mientras se guardaba. Recarga la página para ver el valor actual.'
                );
            }

            AspiranteActividad::registrar(
                $aspiranteId,
                AspiranteActividad::CAMBIO_ESTADO,
                $nota === '' ? null : $nota,
                (string) $aspirante['estado'],
                $estadoNuevo,
                $usuarioId
            );

            Auditoria::registrar($usuarioId, 'aspirante_estado_cambiado', 'aspirantes', $aspiranteId, [
                'antes' => $aspirante['estado'],
                'despues' => $estadoNuevo,
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Otorga o retira el permiso de mensajería por WhatsApp.
     *
     * El medio es obligatorio al autorizar: hay que poder distinguir una
     * autorización verbal de una escrita. Al revocar se conserva la fecha y el
     * usuario de la autorización original como evidencia de que existió.
     */
    public function cambiarAutorizacion(
        int $aspiranteId,
        string $valorNuevo,
        ?string $medio,
        ?string $nota,
        int $usuarioId
    ): void {
        $aspirante = $this->debeExistir($aspiranteId);

        if (!in_array($valorNuevo, Aspirante::AUTORIZACIONES, true)) {
            throw new InvalidArgumentException('El valor de autorización no es válido.');
        }
        if ($valorNuevo === 'no_autorizado') {
            throw new InvalidArgumentException(
                'Para retirar un permiso usa «Revocar»; deja constancia de quién y cuándo.'
            );
        }
        $valorActual = (string) $aspirante['autorizacion_whatsapp'];
        if ($valorActual === $valorNuevo) {
            throw new InvalidArgumentException('La autorización ya está registrada con ese valor.');
        }

        $medio = trim((string) ($medio ?? ''));
        if ($valorNuevo === 'autorizado' && !in_array($medio, Aspirante::MEDIOS_AUTORIZACION, true)) {
            throw new InvalidArgumentException(
                'Indica cómo se obtuvo la autorización: verbal, escrita o registrada en el sistema.'
            );
        }

        $nota = trim((string) ($nota ?? ''));
        if ($nota === '') {
            throw new InvalidArgumentException(
                'Describe la evidencia disponible (por ejemplo: «firmó el formato de autorización en el estand»).'
            );
        }
        if (mb_strlen($nota) > 500) {
            throw new InvalidArgumentException('La nota no debe exceder 500 caracteres.');
        }

        $tipo = $valorNuevo === 'autorizado'
            ? AspiranteActividad::AUTORIZACION_OTORGADA
            : AspiranteActividad::AUTORIZACION_REVOCADA;

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if (!Aspirante::cambiarAutorizacion($aspiranteId, $valorActual, $valorNuevo, $medio ?: null, $usuarioId)) {
                throw new RuntimeException(
                    'La autorización cambió mientras se guardaba. Recarga la página para ver el valor actual.'
                );
            }

            AspiranteActividad::registrar($aspiranteId, $tipo, $nota, $valorActual, $valorNuevo, $usuarioId);

            Auditoria::registrar($usuarioId, 'aspirante_autorizacion_actualizada', 'aspirantes', $aspiranteId, [
                'antes' => $valorActual,
                'despues' => $valorNuevo,
                'medio' => $valorNuevo === 'autorizado' ? $medio : null,
            ]);

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** Programación o cancelación explícita de la próxima acción. */
    public function programarProximaAccion(int $aspiranteId, mixed $fechaHora, int $usuarioId): void
    {
        $aspirante = $this->debeExistir($aspiranteId);
        $nueva = AspiranteRegistro::fechaHoraValida($fechaHora);
        if ($nueva === $aspirante['proxima_accion_at']) {
            throw new InvalidArgumentException('La próxima acción ya está programada en esa fecha y hora.');
        }

        Aspirante::actualizarProximaAccion($aspiranteId, $nueva);
        AspiranteActividad::registrar(
            $aspiranteId,
            AspiranteActividad::PROXIMA_ACCION,
            $nueva === null ? 'Seguimiento programado cancelado.' : null,
            $aspirante['proxima_accion_at'],
            $nueva,
            $usuarioId
        );
        Auditoria::registrar($usuarioId, 'aspirante_proxima_accion', 'aspirantes', $aspiranteId, [
            'antes' => $aspirante['proxima_accion_at'],
            'despues' => $nueva,
        ]);
    }

    /** Reemplaza las carreras marcadas, con nota obligatoria en el historial. */
    public function reemplazarCarreras(int $aspiranteId, mixed $carreraIds, ?string $nota, int $usuarioId): void
    {
        $this->debeExistir($aspiranteId);
        $nuevos = Carrera::validarSeleccion($carreraIds);
        $nota = trim((string) ($nota ?? ''));
        if ($nota === '') {
            throw new InvalidArgumentException('Explica brevemente por qué cambian las carreras de interés.');
        }

        $anteriores = array_map(
            static fn (array $c): int => (int) $c['id'],
            AspiranteCarrera::porAspirante($aspiranteId)
        );

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            AspiranteCarrera::reemplazar($aspiranteId, $nuevos);
            AspiranteActividad::registrar(
                $aspiranteId,
                AspiranteActividad::NOTA,
                $nota,
                implode(',', $anteriores) ?: null,
                implode(',', $nuevos) ?: null,
                $usuarioId
            );
            Auditoria::registrar($usuarioId, 'aspirante_carreras_actualizadas', 'aspirantes', $aspiranteId, [
                'antes' => $anteriores,
                'despues' => $nuevos,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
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
