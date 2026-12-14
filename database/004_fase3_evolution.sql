-- AulaSender — Fase 3: configuración de Evolution y registro idempotente de eventos.
-- La base de Evolution se mantiene separada de la base interna de AulaSender.

CREATE TABLE IF NOT EXISTS instancias_whatsapp (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    modo ENUM('integrated', 'external') NOT NULL DEFAULT 'external',
    url_api VARCHAR(255) NULL,
    api_key_cifrada TEXT NULL,
    nombre_instancia VARCHAR(100) NOT NULL,
    webhook_secret_cifrado TEXT NOT NULL,
    webhook_secret_hash CHAR(64) NOT NULL,
    estado_conexion ENUM('close', 'connecting', 'open', 'error') NOT NULL DEFAULT 'close',
    numero_vinculado VARCHAR(32) NULL,
    ultima_verificacion_en DATETIME NULL,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS evolution_eventos_webhook (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo_evento VARCHAR(100) NOT NULL,
    nombre_instancia VARCHAR(100) NOT NULL,
    hash_evento CHAR(64) NOT NULL,
    recibido_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_evolution_eventos_hash (hash_evento),
    KEY idx_evolution_eventos_tipo_fecha (tipo_evento, recibido_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
