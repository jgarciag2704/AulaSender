-- AulaSender — Fase 2: conservar el conteo de teléfonos excluidos por importación.
SET @columna_excluidas_existe = (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'importaciones'
      AND column_name = 'filas_excluidas'
);

SET @sql_migracion = IF(
    @columna_excluidas_existe = 0,
    'ALTER TABLE importaciones ADD COLUMN filas_excluidas INT UNSIGNED NOT NULL DEFAULT 0 AFTER filas_duplicadas',
    'SELECT 1'
);

PREPARE migracion_exclusiones FROM @sql_migracion;
EXECUTE migracion_exclusiones;
DEALLOCATE PREPARE migracion_exclusiones;
