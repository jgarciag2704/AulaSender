<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\InstanciaWhatsapp;
use App\Services\Database;
use App\Services\EvolutionConfiguracion;
use App\Services\EvolutionWebhookException;
use App\Services\EvolutionWebhookProcessor;
use App\Services\SecretCipher;
use RuntimeException;

function assertEvolutionSettingsTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$testAppKey = base64_encode(random_bytes(32));
$_ENV['APP_KEY'] = $testAppKey;
putenv('APP_KEY=' . $testAppKey);
$pdo = Database::connection();
$pdo->beginTransaction();

try {
    $pdo->exec('DELETE FROM instancias_whatsapp WHERE id = 1');
    EvolutionConfiguracion::guardar(
        'external',
        'https://evolution.example.test',
        'external-test-secret',
        'aulasender-test'
    );
    $settings = InstanciaWhatsapp::obtener();
    assertEvolutionSettingsTest($settings !== null, 'Debe guardar la configuración de instancia.');
    assertEvolutionSettingsTest(
        !str_contains($settings['api_key_cifrada'], 'external-test-secret'),
        'La API Key no debe persistirse en texto plano.'
    );
    assertEvolutionSettingsTest(
        (new SecretCipher())->decrypt($settings['api_key_cifrada']) === 'external-test-secret',
        'La API Key cifrada debe poder recuperarse en el backend.'
    );
    assertEvolutionSettingsTest(
        hash_equals(
            $settings['webhook_secret_hash'],
            hash('sha256', (new SecretCipher())->decrypt($settings['webhook_secret_cifrado']))
        ),
        'El secreto enviado a Evolution debe coincidir con el verificador del webhook.'
    );
    $publicSettings = EvolutionConfiguracion::valoresPublicos();
    assertEvolutionSettingsTest(
        $publicSettings['api_key_configurada'] === true
        && !array_key_exists('api_key', $publicSettings)
        && !array_key_exists('api_key_cifrada', $publicSettings),
        'La vista pública solo debe recibir el indicador de credencial configurada.'
    );

    $secretoWebhook = (new SecretCipher())->decrypt($settings['webhook_secret_cifrado']);
    $procesador = new EvolutionWebhookProcessor();
    $cuerpoEvento = '{"event":"CONNECTION_UPDATE","instance":"aulasender-test","data":{"state":"open"}}';
    assertEvolutionSettingsTest(
        $procesador->procesar($secretoWebhook, $cuerpoEvento),
        'Debe autenticar y registrar el primer webhook.'
    );
    assertEvolutionSettingsTest(
        !$procesador->procesar($secretoWebhook, $cuerpoEvento),
        'Debe ignorar un webhook idéntico ya recibido.'
    );
    try {
        $procesador->procesar('token-incorrecto', $cuerpoEvento);
        throw new RuntimeException('Debe rechazar webhooks sin el token compartido.');
    } catch (EvolutionWebhookException $exception) {
        assertEvolutionSettingsTest($exception->httpStatus === 401, 'Debe rechazar el token incorrecto.');
    }

    try {
        $procesador->procesar(
            $secretoWebhook,
            '{"event":"MESSAGES_UPSERT","instance":"aulasender-test"}'
        );
        throw new RuntimeException('No debe aceptar eventos que no se registraron en Evolution.');
    } catch (EvolutionWebhookException $exception) {
        assertEvolutionSettingsTest($exception->httpStatus === 400, 'Debe rechazar tipos no autorizados.');
    }
} finally {
    $pdo->rollBack();
}

fwrite(STDOUT, "OK: configuración cifrada, datos públicos sin API Key y webhook idempotente.\n");
