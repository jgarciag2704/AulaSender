<?php

declare(strict_types=1);

namespace App\Services;

interface GatewayEnvio
{
    /**
     * Envía el mensaje y devuelve el identificador confirmado por el
     * proveedor. Los errores se señalan con EnvioFalloException clasificada.
     */
    public function enviar(string $telefono, string $mensaje): string;
}
