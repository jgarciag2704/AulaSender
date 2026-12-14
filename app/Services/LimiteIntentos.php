<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Limite de intentos de inicio de sesion (A6).
 *
 * Antes de esta clase, `Auth::intentarLogin()` no tenia ningun freno: se podian
 * probar contrasenas indefinidamente contra `login.php`, la unica pagina publica
 * del sistema, con credenciales institucionales.
 *
 * Tres niveles deliberadamente distintos:
 *
 *   1. correo + IP — umbral bajo. Ataque dirigido a una cuenta conocida.
 *   2. correo      — umbral medio. Quien reparte intentos entre muchas IPs.
 *   3. IP          — umbral ALTO a proposito. Detras de puertos publicados de
 *      Docker (o de un proxy que no reescribe), TODOS los usuarios comparten una
 *      misma IP: un limite agresivo por IP permitiria a un atacante cerrar el
 *      acceso de toda la escuela con unos pocos intentos. Solo se activa a
 *      volumen de barrido.
 *
 * Compensacion aceptada y documentada: el nivel 2 permite que quien conozca un
 * correo lo bloquee temporalmente. Es el intercambio estandar para evitar algo
 * peor (adivinar la contrasena), y el bloqueo es corto y autodegadativo.
 *
 * No se cuenta en la sesion: el atacante no tiene, y sacaria contador nuevo en
 * cada intento.
 */
final class LimiteIntentos
{
    /** Ajustable por entorno para operacion. */
    public static function limites(): array
    {
        return [
            'par' => max(3, (int) env('LOGIN_MAX_INTENTOS_PAR', 5)),
            'correo' => max(3, (int) env('LOGIN_MAX_INTENTOS_CORREO', 8)),
            'ip' => max(10, (int) env('LOGIN_MAX_INTENTOS_IP', 40)),
            'ventana_min' => max(1, (int) env('LOGIN_VENTANA_MINUTOS', 15)),
        ];
    }

    /**
     * Correos normalizados a minusculas: `usuarios.email` se compara con colacion
     * insensible a mayusculas, asi que sin esto `Admin@x` y `admin@x` serian dos
     * contadores distintos y el limite se evadiria cambiando mayusculas.
     */
    public static function claveCorreo(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * Segundos que faltan antes de poder reintentar; null si puede intentar.
     */
    public static function bloqueado(?string $ip, string $email): ?int
    {
        // En CLI no hay cliente al que limitar: las suites de integracion del
        // proyecto llaman a Auth::intentarLogin() directamente y su contrato de
        // codigos de salida no debe cambiar por esto.
        if (PHP_SAPI === 'cli') {
            return null;
        }

        $limit = self::limites();
        $correo = self::claveCorreo($email);
        $pdo = Database::connection();
        $ventana = $limit['ventana_min'];

        $nPar = self::contar(
            $pdo,
            'SELECT COUNT(*) FROM intentos_login WHERE ip = ? AND email = ?
              AND ocurrido_en > CURRENT_TIMESTAMP - INTERVAL ? MINUTE',
            [$ip, $correo, $ventana]
        );
        $nCorreo = self::contar(
            $pdo,
            'SELECT COUNT(*) FROM intentos_login WHERE email = ?
              AND ocurrido_en > CURRENT_TIMESTAMP - INTERVAL ? MINUTE',
            [$correo, $ventana]
        );
        $nIp = ($ip === null || $ip === '')
            ? 0
            : self::contar(
                $pdo,
                'SELECT COUNT(*) FROM intentos_login WHERE ip = ?
                  AND ocurrido_en > CURRENT_TIMESTAMP - INTERVAL ? MINUTE',
                [$ip, $ventana]
            );

        $disparaCorreo = $nPar >= $limit['par'] || $nCorreo >= $limit['correo'];
        $disparaIp = $ip !== null && $ip !== '' && $nIp >= $limit['ip'];
        if (!$disparaCorreo && !$disparaIp) {
            return null;
        }

        // El bloqueo es lo que reste de la ventana desde el intento mas reciente
        // del ambito disparado: se autodegadaba sin necesitar un job de limpieza.
        $ultimos = [];
        if ($disparaCorreo) {
            $ultimos[] = self::ultimo($pdo, 'SELECT UNIX_TIMESTAMP(MAX(ocurrido_en)) FROM intentos_login WHERE email = ?', [$correo]);
        }
        if ($disparaIp) {
            $ultimos[] = self::ultimo($pdo, 'SELECT UNIX_TIMESTAMP(MAX(ocurrido_en)) FROM intentos_login WHERE ip = ?', [$ip]);
        }
        $ultimo = 0;
        foreach ($ultimos as $valor) {
            $ultimo = max($ultimo, $valor);
        }
        if ($ultimo === 0) {
            return $ventana * 60;
        }

        $faltan = ($ventana * 60) - (time() - $ultimo);

        return $faltan > 0 ? $faltan : null;
    }

    private static function contar(PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        foreach ($params as $indice => $valor) {
            if ($valor === null) {
                $stmt->bindValue($indice + 1, null, PDO::PARAM_NULL);
                continue;
            }
            $stmt->bindValue($indice + 1, $valor, is_int($valor) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private static function ultimo(PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $valor = $stmt->fetchColumn();

        return $valor === null || $valor === false ? 0 : (int) $valor;
    }

    public static function registrarFallo(?string $ip, string $email): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('INSERT INTO intentos_login (ip, email) VALUES (:ip, :email)');
        $stmt->execute([
            'ip' => $ip === null || $ip === '' ? null : mb_substr($ip, 0, 45),
            'email' => mb_substr(self::claveCorreo($email), 0, 190),
        ]);
        self::purgar($pdo);
    }

    /** Al acertar se borran los fallos del correo: el legitimo no paga el error. */
    public static function limpiar(string $email): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $stmt = Database::connection()->prepare('DELETE FROM intentos_login WHERE email = ?');
        $stmt->execute([self::claveCorreo($email)]);
    }

    /**
     * Poda barata sin scheduler (el proyecto no tiene), al estilo de
     * InstanciaWhatsapp::registrarWebhook(): se limpia la tabla en inserts
     * esporadicos en lugar de necesitar un proceso periodico.
     */
    private static function purgar(PDO $pdo): void
    {
        if (random_int(1, 25) !== 1) {
            return;
        }
        $pdo->exec('DELETE FROM intentos_login WHERE ocurrido_en < CURRENT_TIMESTAMP - INTERVAL 1 DAY');
    }

    /** Conteo total o por ambito: lo usan las pruebas y la pantalla de soporte. */
    public static function contarFallos(?string $ip = null, ?string $email = null): int
    {
        $pdo = Database::connection();
        if ($ip !== null && $email !== null) {
            return self::contar($pdo, 'SELECT COUNT(*) FROM intentos_login WHERE ip = ? AND email = ?', [$ip, self::claveCorreo($email)]);
        }
        if ($email !== null) {
            return self::contar($pdo, 'SELECT COUNT(*) FROM intentos_login WHERE email = ?', [self::claveCorreo($email)]);
        }
        if ($ip !== null) {
            return self::contar($pdo, 'SELECT COUNT(*) FROM intentos_login WHERE ip = ?', [$ip]);
        }

        return (int) $pdo->query('SELECT COUNT(*) FROM intentos_login')->fetchColumn();
    }
}
