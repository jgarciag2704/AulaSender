<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Services\RenderizadorMensajes;

function assertVariables(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectErrorVariables(callable $fn, string $debeContener): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $exception) {
        assertVariables(
            str_contains($exception->getMessage(), $debeContener),
            'El error esperado no coincide: ' . $exception->getMessage()
        );
        return;
    }
    throw new RuntimeException('Se esperaba un error de validación y no ocurrió.');
}

// Extracción válida de variables.
$usadas = RenderizadorMensajes::validar('Hola {{nombre}}, tu matrícula {{matricula}} está en {{carrera}}.');
assertVariables(
    $usadas === ['nombre', 'matricula', 'carrera'],
    'Debe devolver las variables usadas sin duplicados y en orden de aparición.'
);

$repetidas = RenderizadorMensajes::validar('{{nombre}} y {{nombre}} otra vez');
assertVariables($repetidas === ['nombre'], 'No debe duplicar variables repetidas.');

assertVariables(RenderizadorMensajes::validar('Mensaje fijo sin variables') === [], 'Un mensaje sin variables es válido.');

// Rechazo de plantillas inválidas.
expectErrorVariables(
    static fn () => RenderizadorMensajes::validar(''),
    'obligatorio'
);
expectErrorVariables(
    static fn () => RenderizadorMensajes::validar(str_repeat('a', 4001)),
    '4000'
);
expectErrorVariables(
    static fn () => RenderizadorMensajes::validar('Hola {{telefono}}'),
    'no es válida'
);
expectErrorVariables(
    static fn () => RenderizadorMensajes::validar('Hola {{ Nombre }}'),
    'Revisa los marcadores'
);
expectErrorVariables(
    static fn () => RenderizadorMensajes::validar('Hola {{}}'),
    'Revisa los marcadores'
);

// Renderizado con datos completos y vacíos.
$plantilla = "{{nombre}}, matrícula {{matricula}} de {{carrera}} en {{periodo}}.";
assertVariables(
    RenderizadorMensajes::renderizar($plantilla, [
        'nombre' => 'Ana López',
        'matricula' => 'A-100',
        'carrera' => 'Informática',
        'periodo' => '2026',
    ]) === 'Ana López, matrícula A-100 de Informática en 2026.',
    'Debe sustituir todas las variables.'
);

assertVariables(
    RenderizadorMensajes::renderizar($plantilla, ['nombre' => 'Ana']) === 'Ana, matrícula  de  en .',
    'Los datos faltantes o nulos deben quedar como texto vacío.'
);

assertVariables(
    !str_contains(RenderizadorMensajes::renderizar($plantilla, []), '{{'),
    'No deben quedar marcadores sin sustituir.'
);

fwrite(STDOUT, "OK: validación de plantillas, variables y renderizado.\n");
