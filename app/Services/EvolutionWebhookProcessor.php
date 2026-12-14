<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InstanciaWhatsapp;
use JsonException;

final class EvolutionWebhookProcessor
{
    public function procesar(string $token, string $body): bool
    {
        $instancia = InstanciaWhatsapp::obtener();
        if (
            $instancia === null
            || $token === ''
            || !hash_equals(
                (string) $instancia['webhook_secret_hash'],
                hash('sha256', $token)
            )
        ) {
            throw new EvolutionWebhookException('Autenticación de webhook inválida.', 401);
        }
        if ($body === '' || strlen($body) > 1048576) {
            throw new EvolutionWebhookException('El cuerpo del webhook no es válido.', 400);
        }

        try {
            $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new EvolutionWebhookException('El webhook no contiene JSON válido.', 400);
        }
        if (!is_array($payload)) {
            throw new EvolutionWebhookException('El cuerpo del webhook no es válido.', 400);
        }

        $evento = $payload['event'] ?? null;
        $nombreInstancia = $payload['instance'] ?? null;
        if (
            !is_string($evento)
            || !in_array($evento, ['CONNECTION_UPDATE', 'QRCODE_UPDATED'], true)
            || !is_string($nombreInstancia)
            || !hash_equals((string) $instancia['nombre_instancia'], $nombreInstancia)
        ) {
            throw new EvolutionWebhookException('El tipo o la instancia del webhook no está permitido.', 400);
        }

        return InstanciaWhatsapp::registrarWebhook(
            $evento,
            $nombreInstancia,
            hash('sha256', $body)
        );
    }
}
