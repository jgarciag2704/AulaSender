<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ajuste;

/**
 * Marca del despliegue: color de acento usado en botones principales,
 * navegación y pasos. No es multitenant — aplica a toda la instancia.
 */
final class Marca
{
    public const CLAVE = 'color_acento';
    public const POR_DEFECTO = '#0f172a'; // slate-900 (apariencia original)

    /** Opciones razonables para identidad escolar (nombre, hex). */
    public const PRESETS = [
        'Pizarra (por defecto)' => self::POR_DEFECTO,
        'Azul institucional' => '#1d4ed8',
        'Verde plantel' => '#047857',
        'Petróleo' => '#0e7490',
        'Vino escolar' => '#9f1239',
        'Morado' => '#6d28d9',
        'Mostaza' => '#a16207',
    ];

    public static function acento(): string
    {
        try {
            $guardado = Ajuste::obtener(self::CLAVE, self::POR_DEFECTO);
        } catch (\Throwable $exception) {
            // Una tabla de ajustes ilegible no debe tumbar las pantallas.
            return self::POR_DEFECTO;
        }
        return self::validar($guardado) ? self::normalizar($guardado) : self::POR_DEFECTO;
    }

    public static function validar(string $hex): bool
    {
        return preg_match('/^#?[0-9a-fA-F]{6}$/', trim($hex)) === 1;
    }

    public static function normalizar(string $hex): string
    {
        $hex = trim($hex);
        return strtolower(str_starts_with($hex, '#') ? $hex : '#' . $hex);
    }

    /** Versión oscurecida (para hover) mezclando un 20 % hacia negro. */
    public static function oscurecer(string $hex, float $factor = 0.8): string
    {
        [$r, $g, $b] = self::canales($hex);
        return sprintf('#%02x%02x%02x', (int) round($r * $factor), (int) round($g * $factor), (int) round($b * $factor));
    }

    /** Versión suave (fondos tenues) mezclando un 90 % hacia blanco. */
    public static function aclarar(string $hex, float $factor = 0.9): string
    {
        [$r, $g, $b] = self::canales($hex);
        return sprintf(
            '#%02x%02x%02x',
            (int) round($r + (255 - $r) * $factor),
            (int) round($g + (255 - $g) * $factor),
            (int) round($b + (255 - $b) * $factor)
        );
    }

    /**
     * CSS con las variables de marca. Se inyecta una sola vez por página
     * desde la barra de navegación compartida.
     */
    public static function estilosCss(?string $acento = null): string
    {
        $acento = $acento ?? self::acento();
        return ':root{--acento:' . $acento . ';--acento-oscuro:' . self::oscurecer($acento) . ';--acento-suave:' . self::aclarar($acento) . ';}'
            . '.bg-acento{background-color:var(--acento);color:#fff;}'
            . '.hover-acento:hover{background-color:var(--acento-oscuro);}'
            . '.bg-acento-suave{background-color:var(--acento-suave);}'
            . '.text-acento{color:var(--acento);}';
    }

    /** @return array{0:int,1:int,2:int} */
    private static function canales(string $hex): array
    {
        $hex = ltrim(self::normalizar($hex), '#');
        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }
}
