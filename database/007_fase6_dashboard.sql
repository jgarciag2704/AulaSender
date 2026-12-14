-- AulaSender — Fase 6: índices para métricas del dashboard e historial.
-- Reejecutable: cada índice se añade solo si falta.

SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campana_destinatarios ADD KEY idx_campana_dest_enviado (enviado_en)',
        'SELECT 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campana_destinatarios'
      AND INDEX_NAME = 'idx_campana_dest_enviado'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campanas ADD KEY idx_campanas_actualizado (actualizado_en)',
        'SELECT 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campanas'
      AND INDEX_NAME = 'idx_campanas_actualizado'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
