<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Fallo al enviar, clasificado para decidir el manejo en la cola:
 * permanente (no reintentar), reintentable (volver a pendiente con
 * respaldo) o incierto (resultado desconocido; nunca reintentar a ciegas
 * para evitar duplicados).
 */
final class EnvioFalloException extends RuntimeException
{
    public const PERMANENTE = 'permanente';
    public const REINTENTABLE = 'reintentable';
    public const INCIERTO = 'incierto';

    public function __construct(string $message, public readonly string $tipo)
    {
        parent::__construct($message);
    }
}
