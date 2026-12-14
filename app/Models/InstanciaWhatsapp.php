<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Database;
use RuntimeException;

final class InstanciaWhatsapp
{
    public static function obtener(): ?array
    {
        $stmt = Database::connection()->query(
            'SELECT * FROM instancias_whatsapp WHERE id = 1 LIMIT 1'
        );
        $instancia = $stmt->fetch();

        return $instancia ?: null;
    }

    public static function guardar(
        string $modo,
        ?string $urlApi,
        ?string $apiKeyCifrada,
        string $nombreInstancia,
        string $webhookCifrado,
        string $webhookHash
    ): void {
        if (!in_array($modo, ['integrated', 'external'], true)) {
            throw new RuntimeException('La modalidad Evolution no es válida.');
        }

        $stmt = Database::connection()->prepare(
            'INSERT INTO instancias_whatsapp
                (id, modo, url_api, api_key_cifrada, nombre_instancia,
                 webhook_secret_cifrado, webhook_secret_hash)
             VALUES
                (1, :modo, :url_api, :api_key_cifrada, :nombre_instancia,
                 :webhook_secret_cifrado, :webhook_secret_hash)
             ON DUPLICATE KEY UPDATE
                modo = VALUES(modo),
                url_api = VALUES(url_api),
                api_key_cifrada = VALUES(api_key_cifrada),
                nombre_instancia = VALUES(nombre_instancia),
                webhook_secret_cifrado = VALUES(webhook_secret_cifrado),
                webhook_secret_hash = VALUES(webhook_secret_hash)'
        );
        $stmt->execute([
            'modo' => $modo,
            'url_api' => $urlApi,
            'api_key_cifrada' => $apiKeyCifrada,
            'nombre_instancia' => $nombreInstancia,
            'webhook_secret_cifrado' => $webhookCifrado,
            'webhook_secret_hash' => $webhookHash,
        ]);
    }

    public static function actualizarEstado(
        string $estado,
        ?string $numeroVinculado = null,
        bool $actualizarNumero = false
    ): void {
        if (!in_array($estado, ['close', 'connecting', 'open', 'error'], true)) {
            throw new RuntimeException('El estado de conexión recibido no es válido.');
        }

        $sql = 'UPDATE instancias_whatsapp
                SET estado_conexion = :estado,
                    ultima_verificacion_en = CURRENT_TIMESTAMP';
        if ($actualizarNumero) {
            $sql .= ', numero_vinculado = :numero';
        }
        $sql .= ' WHERE id = 1';

        $stmt = Database::connection()->prepare($sql);
        $parametros = ['estado' => $estado];
        if ($actualizarNumero) {
            $parametros['numero'] = $numeroVinculado;
        }
        $stmt->execute($parametros);
    }

    public static function registrarWebhook(
        string $tipoEvento,
        string $nombreInstancia,
        string $hashEvento
    ): bool {
        Database::connection()->exec(
            'DELETE FROM evolution_eventos_webhook
             WHERE recibido_en < CURRENT_TIMESTAMP - INTERVAL 30 DAY'
        );
        $stmt = Database::connection()->prepare(
            'INSERT IGNORE INTO evolution_eventos_webhook
                (tipo_evento, nombre_instancia, hash_evento)
             VALUES (:tipo_evento, :nombre_instancia, :hash_evento)'
        );
        $stmt->execute([
            'tipo_evento' => $tipoEvento,
            'nombre_instancia' => $nombreInstancia,
            'hash_evento' => $hashEvento,
        ]);

        return $stmt->rowCount() === 1;
    }
}
