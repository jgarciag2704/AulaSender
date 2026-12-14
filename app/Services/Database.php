<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Conexión PDO única por request. Siempre con prepared statements
 * (emulación de prepares desactivada) y excepciones activadas.
 */
final class Database
{
    private static ?PDO $connection = null;

    /**
     * Descarta la conexion para que la siguiente llamada a connection() abra
     * una nueva.
     *
     * Necesario porque el singleton jamas se revalida: si el servidor corta la
     * conexion (reinicio de MySQL, mantenimiento, wait_timeout), todos los
     * intentos futuros fallan con 2006 "MySQL server has gone away" sobre el
     * mismo handle inutil. El worker en --loop se quedaba zombi de forma
     * permanente y las campanas autorizadas se atascaban sin mas aviso.
     *
     * Soltar el PDO cierra el recurso; si habia una transaccion abierta, el
     * servidor hace rollback, que es justo lo que quiere el worker: un reclamo
     * sin commit debe volver a 'pendiente', y uno con commit queda en
     * 'en_proceso' para que recuperarAbandonados() lo marque 'incierto' en vez
     * de reenviar a ciegas.
     */
    public static function reconectar(string $motivo = ''): void
    {
        if (self::$connection === null) {
            return;
        }

        error_log('[DB RECONNECT] ' . ($motivo !== '' ? $motivo : 'se descarta la conexion actual'));
        // Se anula la referencia para que PDO cierre el recurso.
        self::$connection = null;
    }

    public static function connection(): PDO
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $config = require dirname(__DIR__, 2) . '/config/database.php';

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['database'],
            $config['charset']
        );

        try {
            self::$connection = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            // No exponer detalles de conexión en producción.
            error_log('[DB CONNECTION ERROR] ' . $e->getMessage());
            throw new RuntimeException('No fue posible conectar con la base de datos.');
        }

        return self::$connection;
    }
}
