<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use PDO;

final class Usuario
{
    public static function buscarPorEmail(string $email): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM usuarios WHERE email = :email AND activo = 1 LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function buscarPorId(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM usuarios WHERE id = :id AND activo = 1 LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function registrarLogin(int $id): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE usuarios SET ultimo_login_at = NOW() WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
    }

    public static function crear(string $nombre, string $email, string $password, string $rol = 'operador'): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO usuarios (nombre, email, password_hash, rol) VALUES (:nombre, :email, :hash, :rol)'
        );
        $stmt->execute([
            'nombre' => $nombre,
            'email' => $email,
            'hash' => password_hash($password, PASSWORD_ARGON2ID),
            'rol' => $rol,
        ]);
        return (int) Database::connection()->lastInsertId();
    }

    public static function restablecerPasswordAdministrador(int $id, string $password): void
    {
        $stmt = Database::connection()->prepare(
            "UPDATE usuarios
             SET password_hash = :hash
             WHERE id = :id AND activo = 1 AND rol = 'administrador'"
        );
        $stmt->execute([
            'id' => $id,
            'hash' => password_hash($password, PASSWORD_ARGON2ID),
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('No se pudo actualizar la contraseña del administrador.');
        }
    }
}
