<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Usuario;
use App\Services\Auth;
use App\Services\Database;

function assertAuthTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$email = 'auth-test-' . bin2hex(random_bytes(8)) . '@example.invalid';
$password = 'IntegrationTestPassword123';
$resetPassword = 'ResetTestPassword123';
$userId = null;
$pdo = Database::connection();

try {
    $userId = Usuario::crear('Usuario de prueba', $email, $password, 'administrador');

    assertAuthTest(
        !Auth::intentarLogin($email, 'incorrecta'),
        'Debe rechazar una contraseña incorrecta.'
    );
    assertAuthTest(
        Auth::intentarLogin($email, $password),
        'Debe aceptar las credenciales correctas.'
    );
    assertAuthTest(
        (int) Auth::usuarioActual()['id'] === $userId,
        'Debe establecer la identidad autenticada.'
    );

    Auth::cerrarSesion();
    Usuario::restablecerPasswordAdministrador($userId, $resetPassword);
    assertAuthTest(
        !Auth::intentarLogin($email, $password),
        'Debe rechazar la contraseña anterior después del restablecimiento.'
    );
    assertAuthTest(
        Auth::intentarLogin($email, $resetPassword),
        'Debe aceptar la contraseña nueva después del restablecimiento.'
    );
    Auth::cerrarSesion();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM auditoria
         WHERE usuario_id = :usuario_id AND accion IN ('login', 'logout')"
    );
    $stmt->execute(['usuario_id' => $userId]);
    assertAuthTest(
        (int) $stmt->fetchColumn() === 4,
        'Debe auditar los dos logins y los dos logouts.'
    );
} finally {
    if (Auth::usuarioAutenticado()) {
        Auth::cerrarSesion();
    }
    if ($userId !== null) {
        $stmt = $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = :usuario_id');
        $stmt->execute(['usuario_id' => $userId]);
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = :usuario_id');
        $stmt->execute(['usuario_id' => $userId]);
    }
}

fwrite(STDOUT, "OK: autenticación, permisos de sesión y auditoría.\n");
