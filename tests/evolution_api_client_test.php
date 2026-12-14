<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';

$testAppKey = base64_encode(random_bytes(32));
$_ENV['APP_KEY'] = $testAppKey;
putenv('APP_KEY=' . $testAppKey);
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\EvolutionApiClient;
use App\Services\EvolutionApiException;
use App\Services\SecretCipher;
use InvalidArgumentException;
use RuntimeException;

function assertEvolutionClientTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$cipher = new SecretCipher();
$encrypted = $cipher->encrypt('test-api-key');
assertEvolutionClientTest($encrypted !== 'test-api-key', 'El secreto debe almacenarse cifrado.');
assertEvolutionClientTest(
    $cipher->decrypt($encrypted) === 'test-api-key',
    'El secreto debe poder descifrarse con la clave configurada.'
);

$requests = [];
$transport = static function (
    string $method,
    string $url,
    array $headers,
    ?string $body
) use (&$requests): array {
    $requests[] = compact('method', 'url', 'headers', 'body');
    if (str_ends_with($url, '/instance/fetchInstances')) {
        return ['status' => 200, 'body' => '[]'];
    }
    if (str_ends_with($url, '/instance/create')) {
        return [
            'status' => 201,
            'body' => '{"instance":{"instanceName":"aulasender"},"qrcode":{"base64":"data:image/png;base64,AAAA"}}',
        ];
    }
    if (str_ends_with($url, '/instance/connect/aulasender')) {
        return ['status' => 200, 'body' => '{"base64":"data:image/png;base64,AAAA","count":1}'];
    }
    if (str_ends_with($url, '/instance/connectionState/aulasender')) {
        return ['status' => 200, 'body' => '{"instance":{"instanceName":"aulasender","state":"open"}}'];
    }
    if (str_ends_with($url, '/instance/logout/aulasender')) {
        return ['status' => 200, 'body' => '{"success":true,"message":"Instance logged out successfully"}'];
    }
    if (str_ends_with($url, '/instance/restart/aulasender')) {
        return ['status' => 200, 'body' => '{"error":false,"message":"Restarted"}'];
    }
    if (str_ends_with($url, '/webhook/set/aulasender')) {
        return ['status' => 200, 'body' => '{"success":true,"message":"Webhook configured successfully"}'];
    }

    return ['status' => 404, 'body' => '{}'];
};

$client = new EvolutionApiClient('https://evolution.example.test', 'test-api-key', $transport);
$client->verificarConexion();
$create = $client->crearInstancia('aulasender');
$qr = $client->obtenerQr('aulasender');
$state = $client->obtenerEstado('aulasender');
$client->cerrarSesion('aulasender');
$client->reiniciarInstancia('aulasender');
$client->configurarWebhook('aulasender', 'https://aulasender.example.test/webhook_evolution.php', 'webhook-secret');

assertEvolutionClientTest(
    $create['qrcode']['base64'] === 'data:image/png;base64,AAAA'
    && $qr['count'] === 1
    && $state['instance']['state'] === 'open',
    'Debe manejar las respuestas documentadas de instancia, QR y estado.'
);
assertEvolutionClientTest(
    $client->instanciaExiste('aulasender', [
        ['name' => 'aulasender', 'integration' => 'WHATSAPP-BAILEYS', 'connectionStatus' => 'connecting'],
    ])
    && $client->instanciaExiste('aulasender', [
        ['instance' => ['instanceName' => 'aulasender']],
    ])
    && !$client->instanciaExiste('otra', [
        ['name' => 'aulasender'],
    ]),
    'Debe reconocer los formatos de instancia de Evolution y evitar crear duplicados.'
);
assertEvolutionClientTest(
    count(array_filter(
        $requests,
        static fn (array $request): bool => in_array('apikey: test-api-key', $request['headers'], true)
    )) === 7,
    'Cada llamada debe autenticar con el encabezado apikey documentado.'
);

$createRequest = $requests[1];
$createBody = json_decode((string) $createRequest['body'], true, 512, JSON_THROW_ON_ERROR);
assertEvolutionClientTest(
    $createRequest['method'] === 'POST'
    && $createBody === [
        'instanceName' => 'aulasender',
        'qrcode' => true,
        'integration' => 'WHATSAPP-BAILEYS',
    ],
    'La creación debe usar el esquema oficial mínimo.'
);

$webhookRequest = $requests[6];
$webhookBody = json_decode((string) $webhookRequest['body'], true, 512, JSON_THROW_ON_ERROR);
assertEvolutionClientTest(
    $webhookRequest['method'] === 'POST'
    && $webhookBody['webhook']['enabled'] === true
    && $webhookBody['webhook']['url'] === 'https://aulasender.example.test/webhook_evolution.php'
    && $webhookBody['webhook']['headers']['x-aulasender-webhook-token'] === 'webhook-secret'
    && $webhookBody['webhook']['events'] === ['CONNECTION_UPDATE', 'QRCODE_UPDATED'],
    'El webhook debe seguir el esquema anidado de Evolution, limitar eventos y usar encabezado dedicado.'
);

$badStateClient = new EvolutionApiClient(
    'https://evolution.example.test',
    'test-api-key',
    static fn (): array => ['status' => 200, 'body' => '{"instance":{"state":"unknown"}}']
);
try {
    $badStateClient->obtenerEstado('aulasender');
    throw new RuntimeException('Debe rechazar estados fuera del contrato conocido.');
} catch (EvolutionApiException $exception) {
    assertEvolutionClientTest(
        !str_contains($exception->getMessage(), 'test-api-key'),
        'Los errores no deben filtrar la API Key.'
    );
}

$unauthorizedClient = new EvolutionApiClient(
    'https://evolution.example.test',
    'test-api-key',
    static fn (): array => ['status' => 401, 'body' => '{"message":"bad key"}']
);
try {
    $unauthorizedClient->verificarConexion();
    throw new RuntimeException('Debe detectar credenciales rechazadas.');
} catch (EvolutionApiException $exception) {
    assertEvolutionClientTest($exception->httpStatus === 401, 'Debe conservar el estado HTTP para diagnóstico.');
    assertEvolutionClientTest(
        !str_contains($exception->getMessage(), 'bad key')
        && !str_contains($exception->getMessage(), 'test-api-key'),
        'La respuesta remota y la API Key no deben filtrarse.'
    );
}

try {
    new EvolutionApiClient('https://user:pass@evolution.example.test', 'test-api-key', $transport);
    throw new RuntimeException('Debe rechazar URL con credenciales embebidas.');
} catch (InvalidArgumentException $exception) {
}

fwrite(STDOUT, "OK: cifrado, endpoints Evolution, QR, estado, webhook y errores sin secretos.\n");
