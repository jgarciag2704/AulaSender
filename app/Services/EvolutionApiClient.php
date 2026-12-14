<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use InvalidArgumentException;
use JsonException;

final class EvolutionApiClient
{
    private readonly Closure $transport;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        ?Closure $transport = null
    ) {
        $parts = parse_url($baseUrl);
        if (
            $parts === false
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('La URL de Evolution debe ser HTTP(S) y no incluir credenciales ni parámetros.');
        }
        if (trim($apiKey) === '' || preg_match('/[\r\n]/', $apiKey)) {
            throw new InvalidArgumentException('Configura la API Key de Evolution antes de continuar.');
        }

        $this->transport = $transport ?? Closure::fromCallable([$this, 'requestWithStreams']);
    }

    public function verificarConexion(): array
    {
        $instancias = $this->request('GET', '/instance/fetchInstances');
        if (!array_is_list($instancias)) {
            throw new EvolutionApiException('Evolution devolvió una lista de instancias no reconocida.');
        }

        return $instancias;
    }

    public function instanciaExiste(string $nombre, array $instancias): bool
    {
        foreach ($instancias as $instancia) {
            if (!is_array($instancia)) {
                continue;
            }

            $nombreEncontrado = $instancia['name'] ?? $instancia['instanceName'] ?? null;
            if ($nombreEncontrado === null && is_array($instancia['instance'] ?? null)) {
                $nombreEncontrado = $instancia['instance']['instanceName'] ?? null;
            }
            if ($nombreEncontrado === $nombre) {
                return true;
            }
        }

        return false;
    }

    public function crearInstancia(string $nombre): array
    {
        return $this->request('POST', '/instance/create', [
            'instanceName' => $nombre,
            'qrcode' => true,
            'integration' => 'WHATSAPP-BAILEYS',
        ]);
    }

    public function obtenerQr(string $nombre): array
    {
        return $this->request('GET', '/instance/connect/' . rawurlencode($nombre));
    }

    public function obtenerEstado(string $nombre): array
    {
        $respuesta = $this->request(
            'GET',
            '/instance/connectionState/' . rawurlencode($nombre)
        );
        $estado = $respuesta['instance']['state'] ?? null;
        if (!in_array($estado, ['open', 'close', 'connecting'], true)) {
            throw new EvolutionApiException('Evolution devolvió un estado de conexión no reconocido.');
        }

        return $respuesta;
    }

    public function cerrarSesion(string $nombre): array
    {
        return $this->request('DELETE', '/instance/logout/' . rawurlencode($nombre));
    }

    public function reiniciarInstancia(string $nombre): array
    {
        $respuesta = $this->request('POST', '/instance/restart/' . rawurlencode($nombre));
        if (($respuesta['error'] ?? false) === true) {
            throw new EvolutionApiException('Evolution no pudo reiniciar la instancia.');
        }

        return $respuesta;
    }

    public function configurarWebhook(
        string $nombre,
        string $url,
        string $token
    ): array {
        return $this->request(
            'POST',
            '/webhook/set/' . rawurlencode($nombre),
            [
                'webhook' => [
                    'enabled' => true,
                    'url' => $url,
                    'events' => ['CONNECTION_UPDATE', 'QRCODE_UPDATED'],
                    'headers' => ['x-aulasender-webhook-token' => $token],
                    'byEvents' => false,
                    'base64' => false,
                ],
            ]
        );
    }

    /**
     * Envía un texto plano por WhatsApp (Evolution API 2.3.8,
     * POST /message/sendText/{instance}). Devuelve el identificador del
     * mensaje confirmado por Evolution.
     */
    public function enviarTexto(string $nombre, string $numero, string $texto): string
    {
        if (preg_match('/^\+?\d{6,20}$/', $numero) !== 1) {
            throw new InvalidArgumentException('El destino no tiene un formato de número válido.');
        }
        if (trim($texto) === '' || mb_strlen($texto) > 4096) {
            throw new InvalidArgumentException('El mensaje a enviar está vacío o excede 4096 caracteres.');
        }

        $respuesta = $this->request('POST', '/message/sendText/' . rawurlencode($nombre), [
            'number' => $numero,
            'text' => $texto,
        ]);
        // Evolution 2.x ha devuelto el id en distintas rutas según la versión
        // (envoltorio estándar, objeto Baileys crudo o lista de mensajes).
        $candidatos = [
            $respuesta['data']['key']['id'] ?? null,
            $respuesta['key']['id'] ?? null,
            $respuesta['messages'][0]['key']['id'] ?? null,
            $respuesta['data']['messages'][0]['key']['id'] ?? null,
        ];
        $messageId = null;
        foreach ($candidatos as $candidato) {
            if (is_string($candidato) && $candidato !== '' && strlen($candidato) <= 120) {
                $messageId = $candidato;
                break;
            }
        }
        if ($messageId === null) {
            $claves = array_keys($respuesta);
            if (isset($respuesta['data']) && is_array($respuesta['data'])) {
                $claves[] = 'data:{' . implode(',', array_keys($respuesta['data'])) . '}';
            }
            throw new EvolutionApiException(
                'Evolution aceptó el envío pero no confirmó el identificador del mensaje. Claves: '
                . implode(',', $claves),
                200
            );
        }

        return $messageId;
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        try {
            $body = $payload === null
                ? null
                : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new EvolutionApiException('No fue posible preparar la solicitud a Evolution.');
        }

        $response = ($this->transport)(
            $method,
            rtrim($this->baseUrl, '/') . $path,
            [
                'Accept: application/json',
                'Content-Type: application/json',
                'apikey: ' . $this->apiKey,
            ],
            $body
        );
        if (!is_array($response) || !isset($response['status'], $response['body'])) {
            throw new EvolutionApiException('No se recibió una respuesta válida de Evolution.');
        }

        $status = (int) $response['status'];
        if ($status < 200 || $status >= 300) {
            throw new EvolutionApiException(
                'Evolution respondió con HTTP ' . $status . '. Revisa la URL, la API Key y el estado de la instancia.',
                $status
            );
        }

        try {
            $decoded = json_decode((string) $response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new EvolutionApiException('Evolution respondió con JSON inválido.', $status);
        }
        if (!is_array($decoded)) {
            throw new EvolutionApiException('Evolution respondió con un formato JSON no válido.', $status);
        }

        return $decoded;
    }

    private function requestWithStreams(
        string $method,
        string $url,
        array $headers,
        ?string $body
    ): array {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'timeout' => 10,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $responseBody = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }

        if ($responseBody === false) {
            throw new EvolutionApiException(
                $warning === null
                    ? 'No se pudo contactar con Evolution API.'
                    : 'No se pudo contactar con Evolution API: ' . $warning
            );
        }

        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
                $status = (int) $matches[1];
                break;
            }
        }

        return ['status' => $status, 'body' => $responseBody];
    }
}
