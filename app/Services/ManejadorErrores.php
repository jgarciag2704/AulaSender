<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/**
 * Manejador global de errores.
 *
 * Existe porque hoy un throwable no capturado produce una pagina en blanco con
 * codigo 500 y nadie sabe que paso. Es lo que ocurrio al abrir /aspirantes.php
 * con las tablas sin migrar: PDOException al aire libre, pantalla vacia y cero
 * pistas para el usuario.
 *
 * Dos reglas deliberadas:
 *   1. Al navegador NUNCA se le envia el mensaje tecnico (puede contener nombres
 *      de tabla, columnas o datos personales de un contacto). Se le da un codigo
 *      corto de 8 caracteres para reportar a soporte.
 *   2. En CLI se conserva la semantica de siempre: texto por STDERR y codigo de
 *      salida distinto de cero, para que las pruebas del proyecto sigan fallando
 *      visiblemente. Si aqui imprimieramos HTML y salieramos con 0, las suites
 *      darian "OK" ante errores reales.
 */
final class ManejadorErrores
{
    private static bool $instalado = false;

    private static string $codigo = '';

    /** 'html' para pantallas, 'json' para endpoints de maquina (webhooks). */
    private static string $formato = 'html';

    /** Errores que PHP no entrega como Throwable y exigen shutdown handler. */
    private const FATATES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

    // Se guardan porque el formato de salida (CLI o web) se decide despues de
    // registrar el evento, y en web hay que poder responder sin repetirlos.
    private static string $ultimoTipo = 'Error';
    private static string $ultimoMensaje = '';
    private static string $ultimoArchivo = '';
    private static int $ultimoLinea = 0;

    /**
     * Descarta el buffer de la peticion antes de emitir un flujo grande.
     *
     * Las rutas de descarga (historial CSV hasta 100 000 filas, plantilla) no
     * deben conservar la respuesta en memoria ademas de su propio contenido.
     */
    public static function desactivarBuffer(): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
    }

    public static function instalar(string $formato = 'html'): void
    {
        if (self::$instalado) {
            return;
        }
        self::$instalado = true;
        self::$formato = $formato === 'json' ? 'json' : 'html';
        self::$codigo = substr(bin2hex(random_bytes(8)), 0, 8);

        // Se bufferiza la respuesta de proposito. El SAPI embebido de PHP no trae
        // output_buffering, y sin esto un error a mitad de una vista dejaria HTML
        // incompleto en el navegador y el codigo 500 ya seria irreversible
        // (los bytes salieron). Con el buffer propio, el manejador puede retirar
        // la pagina a medias y devolver una 500 completa.
        if (ob_get_level() === 0) {
            ob_start();
        }

        set_exception_handler(static function (Throwable $excepcion): void {
            self::registrar('Uncaught ' . get_class($excepcion), $excepcion->getMessage(), $excepcion->getFile(), $excepcion->getLine(), $excepcion->getTraceAsString());
            self::responder(self::estadoHttp($excepcion));
            if (PHP_SAPI === 'cli') {
                // 255 es lo que PHP ya usaba para thowables sin capturar: las
                // pruebas y scripts que miran el codigo no cambian de contrato.
                exit(255);
            }
        });

        register_shutdown_function(static function (): void {
            $error = error_get_last();
            if (!is_array($error) || !in_array((int) $error['type'], self::FATATES, true)) {
                return;
            }
            self::registrar('Fatal', (string) $error['message'], (string) $error['file'], (int) $error['line'], '');
            self::responder(500);
            if (PHP_SAPI === 'cli') {
                exit(255);
            }
        });
    }

    /**
     * Codigo HTTP acorde al problema, sin filtrar el motivo al usuario.
     * La base de datos indisponible es transitoria: 503 describe mejor la
     * situacion que un 500 generico y evita que se investige como bug.
     */
    private static function estadoHttp(Throwable $excepcion): int
    {
        if ($excepcion instanceof RuntimeException
            && $excepcion->getMessage() === 'No fue posible conectar con la base de datos.') {
            return 503;
        }

        return 500;
    }

    private static function registrar(string $tipo, string $mensaje, string $archivo, int $linea, string $traza): void
    {
        self::$ultimoTipo = $tipo;
        self::$ultimoMensaje = $mensaje;
        self::$ultimoArchivo = $archivo;
        self::$ultimoLinea = $linea;

        $cabecera = sprintf(
            '[AULASENDER ERROR %s] %s: %s en %s:%d',
            self::$codigo,
            $tipo,
            $mensaje,
            $archivo,
            $linea
        );
        error_log($traza === '' ? $cabecera : $cabecera . PHP_EOL . $traza);
    }

    /**
     * Salida para quien ejecuta.
     *
     * CLI es el operador o las suites de pruebas: ahi el detalle NO es una fuga,
     * es la unica forma de diagnosticar (y muchas pruebas del proyecto buscan el
     * mensaje en la salida). Se conserva ademas el codigo 255 que PHP usa para
     * thowables no capturados, para no cambiar el contrato de los scripts que lo
     * inspectan.
     *
     * En web si se oculta: el mensaje puede traer nombres de tabla o datos de
     * un contacto, y quien lo ve es un navegador.
     */
    private static function responder(int $estado): void
    {
        if (PHP_SAPI === 'cli') {
            $detalle = self::$ultimoMensaje !== ''
                ? self::$ultimoTipo . ': ' . self::$ultimoMensaje . ' en ' . self::$ultimoArchivo . ':' . self::$ultimoLinea
                : self::$ultimoTipo;
            fwrite(STDERR, sprintf(
                'AulaSender: %s (codigo %s; detalle en storage/logs/php-error.log)',
                $detalle,
                self::$codigo
            ) . PHP_EOL);
            return;
        }

        if (self::$formato === 'json') {
            self::responderJson($estado);
            return;
        }

        // Las vistas se incluyen al final del controlador, pero si el error nace
        // a mitad de una pagina ya habria HTML a medias en el buffer: se descarta
        // para que el usuario vea solo la pantalla de error, y mientras no se
        // haya enviado nada aun podemos poner el 500 correcto.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            http_response_code($estado);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store, private');
        }

        $codigo = htmlspecialchars(self::$codigo, ENT_QUOTES, 'UTF-8');
        $titulo = $estado === 503
            ? 'El sistema no pudo conectar con la base de datos'
            : 'Ocurrio un problema inesperado';
        $texto = $estado === 503
            ? 'La base de datos no responde en este momento. Reintenta en unos minutos; si persiste, avisa con el codigo de abajo.'
            : 'La accion no se completo. Intenta de nuevo; si vuelve a pasar, reporta el codigo de abajo.';

        // CSS en linea a proposito: si falla un recurso externo, la pagina de
        // error debe seguir siendo legible.
        echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>UDL AulaSender &middot; ' . $titulo . '</title><style>'
            . 'body{margin:0;background:#f8fafc;color:#1e293b;font:15px/1.6 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px}'
            . '.caja{max-width:34rem;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:28px;box-shadow:0 1px 2px rgba(0,0,0,.05)}'
            . 'h1{margin:0 0 6px;font-size:19px}p{margin:0 0 16px;color:#475569}'
            . 'a{color:#0369a1}code{background:#f1f5f9;border-radius:6px;padding:2px 7px;font-family:ui-monospace,SFMono-Regular,monospace}'
            . '</style></head><body><div class="caja"><h1>' . $titulo . '</h1><p>' . $texto . '</p>'
            . '<p>Codigo: <code>' . $codigo . '</code></p>'
            . '<p><a href="/dashboard.php">Volver al panel</a></p></div></body></html>';
    }

    /** Respuesta para endpoints de maquina: nunca HTML. */
    private static function responderJson(int $estado): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code($estado);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['error' => 'internal_error', 'codigo' => self::$codigo], JSON_UNESCAPED_SLASHES);
    }
}
