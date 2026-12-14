-- AulaSender — Fase 5: cola de envíos, bloqueos y recuperación.
-- Aditiva y reejecutable: cada columna/índice se añade solo si falta
-- (MySQL 8 no soporta ADD COLUMN IF NOT EXISTS).

-- campaigna_destinatarios: bloqueo del worker, trazabilidad e incertidumbre.
SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campana_destinatarios
            ADD COLUMN bloqueado_por VARCHAR(64) NULL,
            ADD COLUMN bloqueado_en DATETIME NULL,
            ADD COLUMN bloqueado_hasta DATETIME NULL,
            ADD COLUMN evolution_message_id VARCHAR(120) NULL,
            ADD COLUMN incierto TINYINT(1) NOT NULL DEFAULT 0',
        'SELECT 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campana_destinatarios'
      AND COLUMN_NAME = 'bloqueado_por'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campana_destinatarios
            ADD KEY idx_campana_dest_reclamo (estado, bloqueado_hasta)',
        'SELECT 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campana_destinatarios'
      AND INDEX_NAME = 'idx_campana_dest_reclamo'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- campanas: marcas de ciclo de vida y ritmo de envío por campaña.
SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campanas
            ADD COLUMN delay_segundos SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            ADD COLUMN iniciada_en DATETIME NULL,
            ADD COLUMN finalizada_en DATETIME NULL',
        'SELECT 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campanas'
      AND COLUMN_NAME = 'iniciada_en'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
