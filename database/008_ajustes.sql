-- AulaSender — Ajustes de la aplicación (marca/colores por despliegue).
-- Simple clave/valor; no convierte el sistema en multitenant: sigue siendo
-- una instancia = una escuela. Reejecutable.

CREATE TABLE IF NOT EXISTS ajustes_app (
    clave VARCHAR(64) NOT NULL PRIMARY KEY,
    valor TEXT NOT NULL,
    actualizado_por BIGINT UNSIGNED NULL,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ajustes_usuario
        FOREIGN KEY (actualizado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
