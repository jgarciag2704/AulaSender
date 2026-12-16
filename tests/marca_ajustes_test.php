<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Ajuste;
use App\Services\Database;
use App\Services\Marca;

function assertMarca(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$pdo = Database::connection();
$clave = 'test_marca_' . bin2hex(random_bytes(4));

try {
    // Validación y normalización.
    assertMarca(Marca::validar('#0b6b38'), 'Hex con # válido.');
    assertMarca(Marca::validar('0B6B38'), 'Hex sin # y en mayúsculas válido.');
    assertMarca(!Marca::validar('#12g456'), 'Rechaza caracteres inválidos.');
    assertMarca(!Marca::validar('#12345'), 'Rechaza hex corto.');
    assertMarca(!Marca::validar('rojo'), 'Rechaza texto.');
    assertMarca(Marca::normalizar('0B6B38') === '#0b6b38', 'Normaliza a minúsculas con #.');

    // Derivados de color.
    assertMarca(Marca::oscurecer('#ffffff') === '#cccccc', 'Oscurecer blanco => #cccccc.');
    assertMarca(Marca::aclarar('#000000') === '#e6e6e6', 'Aclarar negro => #e6e6e6.');

    // CSS utilizable.
    $css = Marca::estilosCss('#82d115');
    assertMarca(str_contains($css, '--acento:#82d115'), 'Incluye la variable de acento.');
    assertMarca(str_contains($css, '.bg-acento'), 'Define la clase utilitaria.');

    // Persistencia clave/valor (clave propia, no toca color_acento real).
    Ajuste::guardar($clave, '#2f8f63', null);
    assertMarca(Ajuste::obtener($clave, '') === '#2f8f63', 'Debe leer lo guardado.');
    Ajuste::guardar($clave, '#047857', null);
    assertMarca(Ajuste::obtener($clave, '') === '#047857', 'El upsert actualiza.');
    assertMarca(Ajuste::obtener('no_existe_' . $clave, 'defecto') === 'defecto', 'Valor por defecto si no existe.');

    // color_acento no debe existir o debe ser válido; si alguien guardó basura, cae al default.
    if (Marca::acento() === Marca::POR_DEFECTO) {
        assertMarca(true, 'sin acento configurado: default');
    } else {
        assertMarca(preg_match('/^#[0-9a-f]{6}$/', Marca::acento()) === 1, 'acento configurado válido');
    }
} finally {
    $stmt = $pdo->prepare('DELETE FROM ajustes_app WHERE clave = :c');
    $stmt->execute(['c' => $clave]);
}

fwrite(STDOUT, "OK: validación hex, derivados de color, persistencia de ajustes y CSS de marca.\n");
