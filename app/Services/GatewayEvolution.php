<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Gateway real contra Evolution API. Clasifica los fallos en permanentes,
 * reintentables o inciertos para que la cola decida sin adivinar.
 */
final class GatewayEvolution implements GatewayEnvio
{
    public function __construct(
        private readonly EvolutionApiClient $cliente,
        private readonly string $nombreInstancia
    ) {
    }

    public function enviar(string $telefono, string $mensaje): string
    {
        try {
            return $this->cliente->enviarTexto($this->nombreInstancia, $telefono, $mensaje);
        } catch (EvolutionApiException $exception) {
            throw new EnvioFalloException(
                $exception->getMessage(),
                self::clasificar($exception->httpStatus)
            );
        } catch (EnvioFalloException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            throw new EnvioFalloException($exception->getMessage(), EnvioFalloException::PERMANENTE);
        } catch (\Throwable $exception) {
            throw new EnvioFalloException(
                'No fue posible confirmar el envío con Evolution.',
                EnvioFalloException::INCIERTO
            );
        }
    }

    private static function clasificar(?int $status): string
    {
        // 429: el proveedor rechazó explícitamente por límite de tasa.
        if ($status === 429) {
            return EnvioFalloException::REINTENTABLE;
        }
        // 4xx de solicitud (número inválido, instancia inexistente, auth):
        // no reintentar este destino.
        if ($status !== null && $status >= 400 && $status < 500) {
            return EnvioFalloException::PERMANENTE;
        }
        // 5xx, timeouts, red o 2xx sin identificador: el mensaje pudo haberse
        // procesado. No se reenvía a ciegas para evitar duplicados.
        return EnvioFalloException::INCIERTO;
    }
}
