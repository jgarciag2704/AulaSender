<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';

$testAppKey = base64_encode(random_bytes(32));
$_ENV['APP_KEY'] = $testAppKey;
putenv('APP_KEY=' . $testAppKey);
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\EnvioFalloException;
use App\Services\EvolutionApiClient;
use App\Services\GatewayEvolution;

function assertEnvio(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function gatewayCon(string $modoRespuesta, ?int &$statusVisto = null): GatewayEvolution
{
    $transport = static function (string $method, string $url, array $headers, ?string $body) use ($modoRespuesta, &$statusVisto): array {
        $statusVisto = null;
        return match ($modoRespuesta) {
            'ok' => ['status' => 201, 'body' => '{"status":201,"response":"Message sent successfully","data":{"key":{"remoteJid":"525512345678@s.whatsapp.net","id":"BAE5ABC123"}}}'],
            'objeto_crudo' => ['status' => 201, 'body' => '{"key":{"remoteJid":"525512345678@s.whatsapp.net","id":"RAW-BAE5"},"messageTimestamp":1}'],
            'lista' => ['status' => 201, 'body' => '{"messages":[{"key":{"id":"LISTA-1"}}]}'],
            'sin_id' => ['status' => 201, 'body' => '{"status":201,"response":"ok"}'],
            'bad_request' => ['status' => 400, 'body' => '{"message":"Invalid number"}'],
            'rate_limit' => ['status' => 429, 'body' => '{"message":"Too many requests"}'],
            'server_error' => ['status' => 500, 'body' => '{"message":"internal"}'],
            default => ['status' => 404, 'body' => '{}'],
        };
    };

    return new GatewayEvolution(
        new EvolutionApiClient('https://evolution.example.test', 'test-api-key', $transport),
        'aulasender'
    );
}

// Envío exitoso: devuelve el id del mensaje.
$gateway = gatewayCon('ok');
$messageId = $gateway->enviar('+525512345678', 'Hola, prueba de campaña.');
assertEnvio($messageId === 'BAE5ABC123', 'Debe devolver el identificador confirmado.');

// Formas alternativas documentadas por el comportamiento real de Evolution.
assertEnvio(gatewayCon('objeto_crudo')->enviar('525512345678', 'Hola') === 'RAW-BAE5', 'Acepta objeto Baileys crudo.');
assertEnvio(gatewayCon('lista')->enviar('525512345678', 'Hola') === 'LISTA-1', 'Acepta lista de mensajes.');

// Validaciones de destino/mensaje antes de contactar la API.
foreach ([['abc', 'x'], ['+52 55 1234 5678', 'x'], ['525512345678', '   ']] as [$numero, $texto]) {
    try {
        gatewayCon('ok')->enviar($numero, $texto);
        throw new RuntimeException('Debe rechazar ' . json_encode([$numero, $texto]));
    } catch (EnvioFalloException $exception) {
        assertEnvio($exception->tipo === EnvioFalloException::PERMANENTE, 'Validaciones locales son fallos permanentes.');
    }
}

// Clasificación de errores del proveedor.
try {
    gatewayCon('bad_request')->enviar('525512345678', 'Hola');
    throw new RuntimeException('Debe fallar con 400.');
} catch (EnvioFalloException $exception) {
    assertEnvio($exception->tipo === EnvioFalloException::PERMANENTE, '400 es fallo permanente.');
}

try {
    gatewayCon('rate_limit')->enviar('525512345678', 'Hola');
    throw new RuntimeException('Debe fallar con 429.');
} catch (EnvioFalloException $exception) {
    assertEnvio($exception->tipo === EnvioFalloException::REINTENTABLE, '429 es reintentable.');
}

try {
    gatewayCon('server_error')->enviar('525512345678', 'Hola');
    throw new RuntimeException('Debe fallar con 500.');
} catch (EnvioFalloException $exception) {
    assertEnvio($exception->tipo === EnvioFalloException::INCIERTO, '500 es resultado incierto.');
}

try {
    gatewayCon('sin_id')->enviar('525512345678', 'Hola');
    throw new RuntimeException('Debe fallar sin id.');
} catch (EnvioFalloException $exception) {
    assertEnvio($exception->tipo === EnvioFalloException::INCIERTO, '2xx sin id es resultado incierto.');
}

// Fallos de red (transport sin respuesta util) tampoco se reintentan a ciegas.
$gatewayRed = new GatewayEvolution(
    new EvolutionApiClient(
        'https://evolution.example.test',
        'test-api-key',
        static fn (): array => ['status' => 0, 'body' => '']
    ),
    'aulasender'
);
try {
    $gatewayRed->enviar('525512345678', 'Hola');
    throw new RuntimeException('Debe fallar sin conexión.');
} catch (EnvioFalloException $exception) {
    assertEnvio($exception->tipo === EnvioFalloException::INCIERTO, 'Error de red es resultado incierto.');
}

fwrite(STDOUT, "OK: enviarTexto, validaciones y clasificación permanente/reintentable/incierto.\n");
