<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/**
 * Huella comparable de un aspirante, usada SOLO para advertir de posibles
 * duplicados. Se construye con el nombre plegado y el teléfono ya normalizado
 * a E.164.
 *
 * El plegado se hace con una tabla explícita de acentos en lugar de iconv():
 * en Windows iconv('UTF-8','ASCII//TRANSLIT') produce «Dise~no Gr'afico» y en
 * Linux «Diseno Grafico», lo que daría huellas distintas para el mismo registro
 * según dónde se ejecutara PHP. Un strtr fijo es idéntico en cualquier
 * plataforma, y eso es imprescindible porque la huella se guarda en la base de
 * datos y se compara después.
 */
final class MarcaCaptura
{
    /** Sustituciones de un solo carácter (minúsculas y mayúsculas acentuadas). */
    private const ACEITOS = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u',
        'À' => 'a', 'È' => 'e', 'Ì' => 'i', 'Ò' => 'o', 'Ù' => 'u',
        'ñ' => 'n', 'Ñ' => 'n',
    ];

    /**
     * Deja el texto en minúsculas, sin acentos y solo con letras y dígitos.
     * Los símbolos y espacios se eliminan a propósito: «María López»,
     * «maria  lopez» y «MARIA LOPEZ.» deben considerarse el mismo nombre.
     */
    public static function plegar(string $texto): string
    {
        $texto = strtr(trim($texto), self::ACEITOS);
        $texto = mb_strtolower($texto, 'UTF-8');

        return preg_replace('/[^a-z0-9]+/u', '', $texto) ?? '';
    }

    /**
     * Huella de un aspirante: nombre normalizado + teléfono E.164.
     *
     * La escuela de procedencia NO entra en la huella a propósito: es el dato que
     * más se escribe distinto («Prepa 3», «CCHS 3», «colegio 3»), y incluirla
     * haría que un duplicado real pasara desapercibido por una errata menor.
     *
     * @param string $nombre       Nombre tal como se capturó.
     * @param string $telefonoE164 Salida de TelefonoNormalizer (con «+»).
     */
    public static function generar(string $nombre, string $telefonoE164): string
    {
        $nombre = self::plegar($nombre);
        if ($nombre === '') {
            throw new InvalidArgumentException('El nombre no aporta datos comparables.');
        }
        if (!preg_match('/^\+\d{6,20}$/', $telefonoE164)) {
            throw new InvalidArgumentException('Se requiere el teléfono en formato E.164 para calcular la marca.');
        }

        return hash('sha256', $nombre . '|' . $telefonoE164);
    }
}
