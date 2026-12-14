<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Gateway de prueba usado por el worker con --simular. Nunca contacta
 * Evolution ni WhatsApp; permite verificar cola, bloqueos, reintentos y
 * recuperación sin enviar mensajes reales.
 */
final class GatewaySimulado implements GatewayEnvio
{
    private int $secuencia = 0;

    public function __construct(private readonly string $modo)
    {
        if (!in_array($modo, ['ok', 'reintentable', 'permanente', 'incierto'], true)) {
            throw new \InvalidArgumentException(
                'Modo de simulación inválido. Use ok, reintentable, permanente o incierto.'
            );
        }
    }

    public function enviar(string $telefono, string $mensaje): string
    {
        $this->secuencia++;
        return match ($this->modo) {
            'ok' => 'SIM-' . $this->secuencia . '-' . substr(hash('sha256', $telefono), 0, 12),
            'reintentable' => throw new EnvioFalloException(
                'Simulación: servicio no disponible (503).',
                EnvioFalloException::REINTENTABLE
            ),
            'permanente' => throw new EnvioFalloException(
                'Simulación: destino rechazado por el proveedor (400).',
                EnvioFalloException::PERMANENTE
            ),
            'incierto' => throw new EnvioFalloException(
                'Simulación: sin confirmación del proveedor.',
                EnvioFalloException::INCIERTO
            ),
        };
    }
}
