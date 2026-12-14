<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Usuario;

final class Auth
{
    public static function iniciarSesionSegura(): void
    {
        $maxIdleSeconds = max(1, (int) env('SESSION_LIFETIME_MINUTES', 120)) * 60;
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.gc_maxlifetime', (string) $maxIdleSeconds);
            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => (env('APP_ENV', 'local') === 'production'),
            ]);
            session_start();
        }

        if (
            isset($_SESSION['_ultima_actividad'])
            && time() - (int) $_SESSION['_ultima_actividad'] > $maxIdleSeconds
        ) {
            $_SESSION = [];
            session_regenerate_id(true);
        }

        // Regenerar periódicamente para mitigar fijación de sesión.
        if (empty($_SESSION['_iniciada_en'])) {
            $_SESSION['_iniciada_en'] = time();
        } elseif (time() - $_SESSION['_iniciada_en'] > 900) {
            session_regenerate_id(true);
            $_SESSION['_iniciada_en'] = time();
        }
        $_SESSION['_ultima_actividad'] = time();
    }

    /** Segundos de espera que falta tras el ultimo intento rechazado, si aplica. */
    public static int $esperaPendiente = 0;

    public static function intentarLogin(string $email, string $password): bool
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null;
        self::$esperaPendiente = 0;

        // Primero el limite: si esta bloqueado, ni se consulta la base de usuarios
        // (evita trabajo inutil y no revela si el correo existe).
        $espera = LimiteIntentos::bloqueado($ip, $email);
        if ($espera !== null) {
            self::$esperaPendiente = $espera;
            Auditoria::registrar(null, 'login_bloqueado', 'usuarios', null, [
                'correo' => mb_substr(LimiteIntentos::claveCorreo($email), 0, 190),
                'espera_segundos' => $espera,
            ]);
            return false;
        }

        $usuario = Usuario::buscarPorEmail($email);
        if (!$usuario || !password_verify($password, $usuario['password_hash'])) {
            LimiteIntentos::registrarFallo($ip, $email);
            Auditoria::registrar(
                $usuario === null ? null : (int) $usuario['id'],
                'login_fallido',
                'usuarios',
                $usuario === null ? null : (int) $usuario['id'],
                ['correo' => mb_substr(LimiteIntentos::claveCorreo($email), 0, 190)]
            );
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['usuario_id'] = $usuario['id'];
        $_SESSION['usuario_rol'] = $usuario['rol'];
        $_SESSION['usuario_nombre'] = $usuario['nombre'];

        // El acceso legitimo no debe arrastrar los fallos previos del correo.
        LimiteIntentos::limpiar($email);

        Usuario::registrarLogin((int) $usuario['id']);
        Auditoria::registrar((int) $usuario['id'], 'login', 'usuarios', (int) $usuario['id']);

        return true;
    }

    public static function cerrarSesion(): void
    {
        $usuarioId = $_SESSION['usuario_id'] ?? null;
        if ($usuarioId) {
            Auditoria::registrar((int) $usuarioId, 'logout', 'usuarios', (int) $usuarioId);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public static function usuarioAutenticado(): bool
    {
        return isset($_SESSION['usuario_id']);
    }

    public static function usuarioActual(): ?array
    {
        if (!self::usuarioAutenticado()) {
            return null;
        }
        return [
            'id' => $_SESSION['usuario_id'],
            'rol' => $_SESSION['usuario_rol'],
            'nombre' => $_SESSION['usuario_nombre'],
        ];
    }

    public static function esAdministrador(): bool
    {
        return ($_SESSION['usuario_rol'] ?? null) === 'administrador';
    }

    public static function tokenCsrf(): string
    {
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    public static function validarCsrf(?string $token): bool
    {
        return is_string($token) && hash_equals($_SESSION['_csrf_token'] ?? '', $token);
    }
}
