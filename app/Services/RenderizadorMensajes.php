<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/**
 * Plantillas de campaña con variables {{nombre}}, {{matricula}},
 * {{carrera}} y {{periodo}}. Valida la plantilla antes de guardarla y
 * renderiza el mensaje final por contacto.
 */
final class RenderizadorMensajes
{
    public const MAX_LONGITUD = 4000;

    public const VARIABLES_PERMITIDAS = ['nombre', 'matricula', 'carrera', 'periodo'];

    /**
     * Valida la plantilla y devuelve las variables usadas (sin duplicados).
     *
     * @return string[]
     */
    public static function validar(string $mensaje): array
    {
        $mensaje = trim($mensaje);
        if ($mensaje === '') {
            throw new InvalidArgumentException('El mensaje de la campaña es obligatorio.');
        }
        if (mb_strlen($mensaje) > self::MAX_LONGITUD) {
            throw new InvalidArgumentException(
                'El mensaje no debe exceder ' . self::MAX_LONGITUD . ' caracteres.'
            );
        }

        if (preg_match('/\{\{(?![a-z_]+\}\})/', $mensaje) === 1) {
            throw new InvalidArgumentException(
                'Revisa los marcadores {{...}}: deben escribirse exactamente '
                . 'como ' . implode(', ', self::listaPlantillas()) . ', sin espacios internos.'
            );
        }

        $usadas = [];
        if (preg_match_all('/\{\{([a-z_]+)\}\}/', $mensaje, $coincidencias) > 0) {
            foreach ($coincidencias[1] as $variable) {
                if (!in_array($variable, self::VARIABLES_PERMITIDAS, true)) {
                    throw new InvalidArgumentException(
                        'La variable {{' . $variable . '}} no es válida. Variables disponibles: '
                        . implode(', ', self::VARIABLES_PERMITIDAS) . '.'
                    );
                }
                $usadas[$variable] = true;
            }
        }

        return array_keys($usadas);
    }

    /**
     * Sustituye las variables con los datos del contacto. Los valores
     * vacíos se reemplazan con una cadena vacía para que el mensaje final
     * no conserve marcadores.
     *
     * @param array<string, string|null> $datos
     */
    public static function renderizar(string $mensaje, array $datos): string
    {
        $reemplazos = [];
        foreach (self::VARIABLES_PERMITIDAS as $variable) {
            $reemplazos['{{' . $variable . '}}'] = trim((string) ($datos[$variable] ?? ''));
        }

        return trim(strtr($mensaje, $reemplazos));
    }

    /**
     * @return string[]
     */
    private static function listaPlantillas(): array
    {
        return array_map(
            static fn (string $variable): string => '{{' . $variable . '}}',
            self::VARIABLES_PERMITIDAS
        );
    }
}
