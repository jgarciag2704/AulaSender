<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\EvolutionWebhookException;
use App\Services\EvolutionWebhookProcessor;
use PDOException;

final class EvolutionWebhookController
{
    private const MAX_BODY_BYTES = 1048576;

    public function manejar(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->responder(405, ['error' => 'method_not_allowed']);
            return;
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY_BYTES) {
            $this->responder(413, ['error' => 'payload_too_large']);
            return;
        }

        $token = $_SERVER['HTTP_X_AULASENDER_WEBHOOK_TOKEN'] ?? '';
        if (!is_string($token) || strlen($token) > 256) {
            $this->responder(401, ['error' => 'unauthorized']);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if ($body === false || $body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            $this->responder(400, ['error' => 'invalid_payload']);
            return;
        }

        try {
            $registrado = (new EvolutionWebhookProcessor())->procesar(
                is_string($token) ? $token : '',
                $body
            );
        } catch (EvolutionWebhookException $exception) {
            $this->responder($exception->httpStatus, ['error' => 'invalid_webhook']);
            return;
        } catch (PDOException $exception) {
            error_log('[EVOLUTION WEBHOOK] No se pudo registrar el evento.');
            $this->responder(500, ['error' => 'event_store_failed']);
            return;
        }

        $this->responder(200, ['accepted' => true, 'duplicate' => !$registrado]);
    }

    private function responder(int $status, array $body): void
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    }
}
