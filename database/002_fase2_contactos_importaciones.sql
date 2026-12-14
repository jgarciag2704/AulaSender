-- AulaSender — Fase 2: contactos, fuentes, importaciones y exclusiones.
-- Aditivo: no altera ni consulta bases escolares externas.

CREATE TABLE IF NOT EXISTS fuentes_contactos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(190) NOT NULL,
    tipo ENUM('manual', 'csv', 'xlsx', 'bd_escolar') NOT NULL,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fuentes_contactos_nombre_tipo (nombre, tipo),
    CONSTRAINT fk_fuentes_contactos_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO fuentes_contactos (nombre, tipo)
VALUES ('Registro manual', 'manual');

CREATE TABLE IF NOT EXISTS contactos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    telefono_original VARCHAR(64) NOT NULL,
    telefono_normalizado VARCHAR(20) NOT NULL,
    matricula VARCHAR(100) NULL,
    carrera VARCHAR(150) NULL,
    periodo VARCHAR(100) NULL,
    fuente_id BIGINT UNSIGNED NULL,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_contactos_telefono (telefono_normalizado),
    KEY idx_contactos_nombre (nombre),
    KEY idx_contactos_matricula (matricula),
    KEY idx_contactos_fuente (fuente_id),
    CONSTRAINT fk_contactos_fuente
        FOREIGN KEY (fuente_id) REFERENCES fuentes_contactos(id) ON DELETE SET NULL,
    CONSTRAINT fk_contactos_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS importaciones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fuente_id BIGINT UNSIGNED NOT NULL,
    nombre_archivo VARCHAR(255) NOT NULL,
    ruta_almacenamiento VARCHAR(255) NOT NULL,
    formato ENUM('csv', 'xlsx') NOT NULL,
    estado ENUM('subida', 'previsualizada', 'completada', 'fallida') NOT NULL DEFAULT 'subida',
    mapeo JSON NULL,
    filas_total INT UNSIGNED NOT NULL DEFAULT 0,
    filas_importadas INT UNSIGNED NOT NULL DEFAULT 0,
    filas_duplicadas INT UNSIGNED NOT NULL DEFAULT 0,
    filas_excluidas INT UNSIGNED NOT NULL DEFAULT 0,
    filas_invalidas INT UNSIGNED NOT NULL DEFAULT 0,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finalizado_en DATETIME NULL,
    KEY idx_importaciones_estado_fecha (estado, creado_en),
    CONSTRAINT fk_importaciones_fuente
        FOREIGN KEY (fuente_id) REFERENCES fuentes_contactos(id),
    CONSTRAINT fk_importaciones_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exclusiones (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    telefono_normalizado VARCHAR(20) NOT NULL,
    motivo VARCHAR(255) NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exclusiones_telefono (telefono_normalizado),
    CONSTRAINT fk_exclusiones_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
