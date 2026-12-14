<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InstanciaWhatsapp;
use InvalidArgumentException;

final class EvolutionConfiguracion
{
    public static function guardar(
        string $modo,
        string $urlApi,
        string $apiKey,
        string $nombreInstancia
    ): void {
        if (!in_array($modo, ['integrated', 'external'], true)) {
            throw new InvalidArgumentException('Selecciona una modalidad de Evolution válida.');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $nombreInstancia)) {
            throw new InvalidArgumentException(
                'El nombre de instancia debe tener entre 3 y 100 caracteres alfanuméricos, puntos, guiones o guiones bajos.'
            );
        }

        $actual = InstanciaWhatsapp::obtener();
        $cifrado = new SecretCipher();
        $urlApi = $modo === 'integrated'
            ? trim((string) env('EVOLUTION_INTERNAL_API_URL', 'http://aulasender_evolution:8080'))
            : trim($urlApi);

        self::validarUrl($urlApi, $modo === 'external');
        $apiKeyCifrada = null;
        if ($modo === 'external') {
            $apiKey = trim($apiKey);
            if ($apiKey === '' && ($actual['modo'] ?? null) === 'external') {
                $apiKeyCifrada = $actual['api_key_cifrada'];
            } elseif ($apiKey !== '') {
                if (strlen($apiKey) > 512 || preg_match('/[\r\n]/', $apiKey)) {
                    throw new InvalidArgumentException('La API Key no tiene un formato permitido.');
                }
                $apiKeyCifrada = $cifrado->encrypt($apiKey);
            } else {
                throw new InvalidArgumentException('La API Key es obligatoria para configurar Evolution externa.');
            }
        }

        if ($actual === null || empty($actual['webhook_secret_cifrado'])) {
            $webhookSecret = bin2hex(random_bytes(32));
            $webhookCifrado = $cifrado->encrypt($webhookSecret);
            $webhookHash = hash('sha256', $webhookSecret);
        } else {
            $webhookCifrado = $actual['webhook_secret_cifrado'];
            $webhookHash = $actual['webhook_secret_hash'];
        }

        InstanciaWhatsapp::guardar(
            $modo,
            $urlApi,
            $apiKeyCifrada,
            $nombreInstancia,
            $webhookCifrado,
            $webhookHash
        );
    }

    public static function cliente(): EvolutionApiClient
    {
        $configuracion = InstanciaWhatsapp::obtener();
        if ($configuracion === null) {
            throw new InvalidArgumentException('Guarda primero la configuración de Evolution.');
        }

        $apiKey = $configuracion['modo'] === 'integrated'
            ? trim((string) env('EVOLUTION_AUTHENTICATION_API_KEY', ''))
            : (new SecretCipher())->decrypt((string) $configuracion['api_key_cifrada']);
        if ($apiKey === '') {
            throw new EvolutionConfiguracionException(
                'Falta EVOLUTION_AUTHENTICATION_API_KEY en .env para usar la modalidad integrada.'
            );
        }

        return new EvolutionApiClient((string) $configuracion['url_api'], $apiKey);
    }

    public static function webhookSecret(): string
    {
        $configuracion = InstanciaWhatsapp::obtener();
        if ($configuracion === null || empty($configuracion['webhook_secret_cifrado'])) {
            throw new EvolutionConfiguracionException('El secreto del webhook no está configurado.');
        }

        return (new SecretCipher())->decrypt((string) $configuracion['webhook_secret_cifrado']);
    }

    public static function urlWebhook(): string
    {
        $configuracion = InstanciaWhatsapp::obtener();
        if (($configuracion['modo'] ?? null) === 'integrated') {
            return 'http://aulasender_web/webhook_evolution.php';
        }

        $baseUrl = rtrim(trim((string) env('APP_URL', '')), '/');
        $parts = parse_url($baseUrl);
        if (
            $parts === false
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new EvolutionConfiguracionException('Configura APP_URL como URL base para recibir webhooks.');
        }
        if (env('APP_ENV', 'local') === 'production' && $parts['scheme'] !== 'https') {
            throw new EvolutionConfiguracionException('En producción APP_URL debe usar HTTPS para recibir webhooks.');
        }

        return $baseUrl . '/webhook_evolution.php';
    }

    public static function valoresPublicos(): array
    {
        $configuracion = InstanciaWhatsapp::obtener();
        if ($configuracion === null) {
            return [
                'modo' => in_array(env('EVOLUTION_MODE'), ['integrated', 'external'], true)
                    ? env('EVOLUTION_MODE')
                    : 'external',
                'url_api' => '',
                'nombre_instancia' => trim((string) env('EVOLUTION_INSTANCE_NAME', 'aulasender')),
                'api_key_configurada' => false,
                'estado_conexion' => 'close',
                'numero_vinculado' => null,
                'ultima_verificacion_en' => null,
            ];
        }

        return [
            'modo' => $configuracion['modo'],
            'url_api' => $configuracion['modo'] === 'external'
                ? $configuracion['url_api']
                : '',
            'nombre_instancia' => $configuracion['nombre_instancia'],
            'api_key_configurada' => $configuracion['modo'] === 'integrated'
                ? trim((string) env('EVOLUTION_AUTHENTICATION_API_KEY', '')) !== ''
                : !empty($configuracion['api_key_cifrada']),
            'estado_conexion' => $configuracion['estado_conexion'],
            'numero_vinculado' => $configuracion['numero_vinculado'],
            'ultima_verificacion_en' => $configuracion['ultima_verificacion_en'],
        ];
    }

    private static function validarUrl(string $url, bool $externa): void
    {
        $partes = parse_url($url);
        if (
            $partes === false
            || !in_array($partes['scheme'] ?? '', ['http', 'https'], true)
            || empty($partes['host'])
            || isset($partes['user'])
            || isset($partes['pass'])
            || isset($partes['query'])
            || isset($partes['fragment'])
            || (isset($partes['port']) && ($partes['port'] < 1 || $partes['port'] > 65535))
        ) {
            throw new InvalidArgumentException(
                'La URL de Evolution debe usar HTTP o HTTPS, sin credenciales ni parámetros.'
            );
        }
        if (
            $externa
            && env('APP_ENV', 'local') === 'production'
            && $partes['scheme'] !== 'https'
        ) {
            throw new InvalidArgumentException('En producción la URL de Evolution debe usar HTTPS.');
        }
    }
}
