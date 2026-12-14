<?php

declare(strict_types=1);

namespace App\Services;

/**
 * IP real del cliente detras de un proxy inverso.
 *
 * Necesario porque en el esquema de produccion hay DOS nginx: el del VPS termina
 * TLS y hace proxy al contenedor, y el interno sirve PHP. Para PHP el peer es el
 * proxy, no la persona, asi que `$_SERVER['REMOTE_ADDR']` es siempre la misma
 * direccion (se compruebo: auditoria solo registraba 172.21.0.1). Sin esto:
 *
 *   - el limite de intentos de login (A6) castiga a toda la institucion por los
 *     errores de una sola persona, y no sirve para rastrear un ataque;
 *   - la auditoria no dice desde donde se hizo nada.
 *
 * Regla de seguridad: la cabecera X-Forwarded-For la controla el cliente salvo
 * que el peer inmediato sea de confianza. Por eso solo se confia cuando
 * REMOTE_ADDR cae dentro de TRUSTED_PROXY_CIDRS; si no, se usa REMOTE_ADDR y se
 * ignora la cabecera. Un visitante no podra fingir su origen anadiendo el header.
 */
final class DireccionCliente
{
    private const CABECERA = 'HTTP_X_FORWARDED_FOR';

    /**
     * Red(es) que reescriben la cabecera. Sin configurar, no se confia en nadie:
     * en desarrollo (sin proxy) se usa siempre REMOTE_ADDR.
     *
     * @return string[]
     */
    public static function proxyConfiados(): array
    {
        $bruto = (string) env('TRUSTED_PROXY_CIDRS', '');
        if (trim($bruto) === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $red): string => trim($red),
            explode(',', $bruto)
        ), static fn (string $red): bool => $red !== ''));
    }

    public static function resolver(): ?string
    {
        // REMOTE_ADDR puede llegar con puerto pegado segun el SAPI; si no se
        // normaliza, no coincide con el CIDR configurado y el proxy se trataria
        // como no confiable (asi se detecto con la prueba de puerto).
        $cruda = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? trim($_SERVER['REMOTE_ADDR'])
            : null;
        $inmediata = $cruda === null ? null : self::normalizar($cruda);
        if ($inmediata === null) {
            return null;
        }

        $proxys = self::proxyConfiados();
        if ($proxys === []) {
            return $inmediata;
        }
        if (!self::dentroDe($inmediata, $proxys)) {
            // El peer no es un proxy nuestro: la cabecera seria inventada.
            return $inmediata;
        }

        $encabezado = $_SERVER[self::CABECERA] ?? null;
        if (!is_string($encabezado) || trim($encabezado) === '') {
            return $inmediata;
        }

        // X-Forwarded-For es "cliente, proxy1, proxy2...". Desde detras del ultimo
        // proxy confiable, la entrada util es la ultima IP NO confiada: si alguien
        // inyecta direcciones falsas al principio de la lista, no la afectan.
        $saltos = array_values(array_filter(array_map(
            static fn (string $tramo): string => trim($tramo),
            explode(',', $encabezado)
        ), static fn (string $tramo): bool => $tramo !== ''));
        if ($saltos === []) {
            return $inmediata;
        }

        for ($i = count($saltos) - 1; $i >= 0; $i--) {
            $ip = self::normalizar($saltos[$i]);
            if ($ip === null) {
                continue;
            }
            if (!self::dentroDe($ip, $proxys)) {
                return $ip;
            }
        }

        // Todos los saltos son proxies de confianza: nos quedamos con el extremo.
        return self::normalizar($saltos[0]) ?? $inmediata;
    }

    /** Separa el puerto (formato IPv6 "[::1]:1234") y exige una IP literal valida. */
    private static function normalizar(string $valor): ?string
    {
        $valor = trim($valor);
        if ($valor === '') {
            return null;
        }
        if (str_starts_with($valor, '[') && str_contains($valor, ']')) {
            $valor = substr($valor, 1, (int) strpos($valor, ']') - 1);
        } elseif (substr_count($valor, ':') === 1 && filter_var($valor, FILTER_VALIDATE_IP) === false) {
            $valor = substr($valor, 0, strpos($valor, ':'));
        }

        return filter_var($valor, FILTER_VALIDATE_IP) !== false ? $valor : null;
    }

    /**
     * @param string[] $redes CIDR (10.0.0.0/8) o IPs sueltas
     */
    private static function dentroDe(string $ip, array $redes): bool
    {
        foreach ($redes as $red) {
            if (!str_contains($red, '/')) {
                $otra = self::normalizar($red);
                if ($otra !== null && hash_equals($otra, $ip)) {
                    return true;
                }
                continue;
            }
            if (self::encaja($ip, $red)) {
                return true;
            }
        }

        return false;
    }

    private static function encaja(string $ip, string $cidr): bool
    {
        [$base, $bits] = explode('/', $cidr, 2);
        $bits = (int) $bits;
        $binIp = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        $binBase = filter_var($base, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        if ($binIp !== false && $binBase !== false) {
            if ($bits < 0 || $bits > 32) {
                return false;
            }
            $mascara = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;

            return (ip2long($binIp) & $mascara) === (ip2long($binBase) & $mascara);
        }

        // IPv6: se compara por prefijo de bytes.
        $largoIp = @inet_pton($ip);
        $largoBase = @inet_pton($base);
        if ($largoIp === false || $largoBase === false || $largoIp === null || $largoBase === null) {
            return false;
        }
        if (strlen($largoIp) !== strlen($largoBase)) {
            return false;
        }
        if ($bits < 0 || $bits > 128) {
            return false;
        }
        $enteros = intdiv($bits, 8);
        if ($enteros > 0 && substr($largoIp, 0, $enteros) !== substr($largoBase, 0, $enteros)) {
            return false;
        }
        $resto = $bits % 8;
        if ($resto === 0 || $enteros >= strlen($largoIp)) {
            return true;
        }
        $mascara = 0xFF << (8 - $resto) & 0xFF;

        return (ord($largoIp[$enteros]) & $mascara) === (ord($largoBase[$enteros]) & $mascara);
    }
}
