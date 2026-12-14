<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Throwable;

final class TelefonoNormalizer
{
    private PhoneNumberUtil $phoneNumberUtil;

    public function __construct()
    {
        $this->phoneNumberUtil = PhoneNumberUtil::getInstance();
    }

    public function normalizar(string $telefono, string $regionPredeterminada = 'MX'): string
    {
        $telefono = trim($telefono);
        if ($telefono === '') {
            throw new InvalidArgumentException('El teléfono es obligatorio.');
        }

        $digitos = preg_replace('/\D+/u', '', $telefono) ?? '';
        $tienePrefijoInternacional = str_starts_with($telefono, '+');

        if (
            !$tienePrefijoInternacional
            && preg_match('/^(?:01|044|045)(\d{10})$/', $digitos, $coincidencia)
        ) {
            $telefono = $coincidencia[1];
        } elseif (preg_match('/^\+?521(\d{10})$/', $digitos, $coincidencia)) {
            $telefono = '+52' . $coincidencia[1];
            $tienePrefijoInternacional = true;
        } elseif (
            !$tienePrefijoInternacional
            && preg_match('/^52(\d{10})$/', $digitos, $coincidencia)
        ) {
            $telefono = '+' . $digitos;
            $tienePrefijoInternacional = true;
        }

        try {
            $numero = $this->phoneNumberUtil->parse(
                $telefono,
                $tienePrefijoInternacional ? null : $regionPredeterminada
            );
        } catch (NumberParseException $exception) {
            throw new InvalidArgumentException(
                'El teléfono no tiene un formato internacional válido.',
                0,
                $exception
            );
        }

        if (!$this->phoneNumberUtil->isValidNumber($numero)) {
            throw new InvalidArgumentException('El teléfono no es válido.');
        }

        return $this->phoneNumberUtil->format($numero, PhoneNumberFormat::E164);
    }

    /**
     * Formatea para mostrar el número vinculado devuelto por Evolution
     * (puede venir en formato legado con «1», p. ej. 5214611234567).
     */
    public static function paraMostrar(?string $numero): ?string
    {
        $numero = trim((string) $numero);
        if ($numero === '') {
            return null;
        }
        try {
            $e164 = (new self())->normalizar('+' . ltrim($numero, '+'));
        } catch (Throwable $exception) {
            return '+' . $numero;
        }
        if (preg_match('/^\+52(\d{10})$/', $e164, $m) === 1) {
            return '+52 ' . substr($m[1], 0, 3) . ' ' . substr($m[1], 3, 3) . ' ' . substr($m[1], 6);
        }
        return $e164;
    }
}
