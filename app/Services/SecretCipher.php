<?php

declare(strict_types=1);

namespace App\Services;

final class SecretCipher
{
    public function encrypt(string $plainText): string
    {
        if ($plainText === '') {
            throw new EvolutionConfiguracionException('No se puede cifrar un secreto vacío.');
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipherText = openssl_encrypt(
            $plainText,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if ($cipherText === false) {
            throw new EvolutionConfiguracionException('No fue posible cifrar el secreto de integración.');
        }

        return implode('.', [
            'v1',
            base64_encode($iv),
            base64_encode($tag),
            base64_encode($cipherText),
        ]);
    }

    public function decrypt(string $encoded): string
    {
        $parts = explode('.', $encoded);
        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            throw new EvolutionConfiguracionException('El secreto cifrado tiene un formato no reconocido.');
        }

        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $cipherText = base64_decode($parts[3], true);
        if ($iv === false || $tag === false || $cipherText === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new EvolutionConfiguracionException('El secreto cifrado está dañado.');
        }

        $plainText = openssl_decrypt(
            $cipherText,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if ($plainText === false) {
            throw new EvolutionConfiguracionException('No fue posible descifrar el secreto de integración.');
        }

        return $plainText;
    }

    private function key(): string
    {
        $encodedKey = trim((string) env('APP_KEY', ''));
        $key = base64_decode($encodedKey, true);
        if ($key === false || strlen($key) !== 32) {
            throw new EvolutionConfiguracionException(
                'APP_KEY debe ser una clave Base64 válida de 32 bytes. Genera una antes de guardar credenciales.'
            );
        }

        return $key;
    }
}
