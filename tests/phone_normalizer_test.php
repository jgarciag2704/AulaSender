<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\TelefonoNormalizer;
use InvalidArgumentException;

function assertPhoneTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$normalizer = new TelefonoNormalizer();
assertPhoneTest(
    $normalizer->normalizar('(55) 1234-5678') === '+525512345678',
    'Debe normalizar un número mexicano de diez dígitos.'
);
assertPhoneTest(
    $normalizer->normalizar('521 55 1234 5678') === '+525512345678',
    'Debe quitar el prefijo móvil mexicano antiguo.'
);
assertPhoneTest(
    $normalizer->normalizar('044 55 1234 5678') === '+525512345678',
    'Debe quitar el prefijo local mexicano antiguo.'
);
assertPhoneTest(
    $normalizer->normalizar('+44 20 7183 8750') === '+442071838750',
    'Debe conservar un número internacional válido.'
);

$rejected = false;
try {
    $normalizer->normalizar('12345');
} catch (InvalidArgumentException) {
    $rejected = true;
}
assertPhoneTest($rejected, 'Debe rechazar números inválidos.');

// Formato de exhibición del número vinculado (formato legado vs. actual).
assertPhoneTest(
    TelefonoNormalizer::paraMostrar('5214611234567') === '+52 461 123 4567',
    'Debe normalizar el formato legado mexicano y agruparlo.'
);
assertPhoneTest(TelefonoNormalizer::paraMostrar(null) === null, 'Un número vacío no debe mostrarse.');
assertPhoneTest(
    TelefonoNormalizer::paraMostrar('no-es-un-numero') === '+no-es-un-numero',
    'Si no se puede analizar, se conserva crudo.'
);

fwrite(STDOUT, "OK: normalización internacional y mexicana.\n");
