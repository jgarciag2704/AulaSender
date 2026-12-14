-- AulaSender — Etapa 2: conversion de aspirantes a contactos y sello de revision.
-- Aditiva y reejecutable (MySQL 8 no admite ADD COLUMN IF NOT EXISTS): cada bloque
-- consulta information_schema y solo actua si falta, igual que 006/007.
-- No modifica datos existentes: las columnas nuevas son NULL o tienen default.

-- ---------------------------------------------------------------------------
-- 1) aspirantes.contacto_id — vinculo 1:1 con el contacto resultante.
--    Decision de diseno (FASE 2.1, correccion C1): relacion 1:1.
--    - NULLable: la mayoria de aspirantes nunca se convierte.
--    - UNIQUE: MySQL/InnoDB admite N valores NULL en un indice unico, asi que
--      "a lo sumo un contacto por aspirante y a lo sumo un aspirante por
--      contacto" se impone en la base sin excluir a los no convertidos.
--    - ON DELETE SET NULL: si despues se borra el contacto, el aspirante
--      conserva su registro y vuelve a ser convertible (mismo criterio que
--      campana_destinatarios.contacto_id en 005).
-- ---------------------------------------------------------------------------
SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE aspirantes
            ADD COLUMN contacto_id BIGINT UNSIGNED NULL,
            ADD COLUMN convertido_en DATETIME NULL',
        'SELECT 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'aspirantes'
      AND COLUMN_NAME = 'contacto_id'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Indice unico (si la columna ya existia sin el, esto lo agrega).
SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE aspirantes ADD UNIQUE KEY uq_aspirantes_contacto (contacto_id)',
        'SELECT 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'aspirantes'
      AND INDEX_NAME = 'uq_aspirantes_contacto'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE aspirantes
            ADD CONSTRAINT fk_aspirantes_contacto
            FOREIGN KEY (contacto_id) REFERENCES contactos(id) ON DELETE SET NULL',
        'SELECT 1'
    )
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'aspirantes'
      AND CONSTRAINT_NAME = 'fk_aspirantes_contacto'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2) campanas: sello de la poblacion revisada.
--    Motivo: Campana::preparar() hace DELETE + reinsercion de los destinatarios
--    mientras la campana esta en 'en_revision' (app/Models/Campana.php:227).
--    Sin esto, al convertir un aspirante en contacto entre "preparar" y
--    "autorizar" la lista que un administrador ya reviso cambia sin que nadie
--    lo vea: se autoriza un numero, no una lista.
--    La solucion no toca el worker ni ColaEnvios: 'ColaEnvios::reclamar()' sigue
--    leyendo solo campana_destinatarios/campanas.
-- ---------------------------------------------------------------------------
SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campanas
            ADD COLUMN revision_hash CHAR(64) NULL,
            ADD COLUMN revision_usuario_id BIGINT UNSIGNED NULL,
            ADD COLUMN revision_en DATETIME NULL',
        'SELECT 1'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campanas'
      AND COLUMN_NAME = 'revision_hash'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE campanas
            ADD CONSTRAINT fk_campanas_revision_usuario
            FOREIGN KEY (revision_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL',
        'SELECT 1'
    )
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'campanas'
      AND CONSTRAINT_NAME = 'fk_campanas_revision_usuario'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Las campanas ya autorizadas o en vuelo conservan su comportamiento: revision_hash
-- queda NULL y la exigencia de revision solo aplica a las rutas nuevas de autorizacion.
