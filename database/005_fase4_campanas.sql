-- AulaSender — Fase 4: campañas, plantillas con variables y destinatarios.
-- Aditivo: no altera tablas de fases anteriores. La tabla
-- campana_destinatarios también servirá de cola para el worker de Fase 5
-- (estados en_proceso/enviado/fallido aún no se escriben en esta fase).

CREATE TABLE IF NOT EXISTS campanas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    mensaje TEXT NOT NULL,
    variables JSON NOT NULL,
    estado ENUM(
        'borrador', 'en_revision', 'autorizada', 'en_envio',
        'pausada', 'completada', 'cancelada'
    ) NOT NULL DEFAULT 'borrador',
    filtro_nombre VARCHAR(150) NULL,
    filtro_carrera VARCHAR(150) NULL,
    filtro_periodo VARCHAR(100) NULL,
    solo_con_matricula TINYINT(1) NOT NULL DEFAULT 0,
    total_destinatarios INT UNSIGNED NOT NULL DEFAULT 0,
    total_excluidos INT UNSIGNED NOT NULL DEFAULT 0,
    total_duplicados_omitidos INT UNSIGNED NOT NULL DEFAULT 0,
    autorizado_por BIGINT UNSIGNED NULL,
    autorizado_en DATETIME NULL,
    nota_autorizacion VARCHAR(255) NULL,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_campanas_estado_fecha (estado, creado_en),
    KEY idx_campanas_nombre (nombre),
    CONSTRAINT fk_campanas_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_campanas_autoriza_usuario
        FOREIGN KEY (autorizado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campana_destinatarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campana_id BIGINT UNSIGNED NOT NULL,
    contacto_id BIGINT UNSIGNED NULL,
    telefono_normalizado VARCHAR(20) NOT NULL,
    nombre_contacto VARCHAR(150) NOT NULL,
    variables JSON NOT NULL,
    mensaje_renderizado TEXT NOT NULL,
    estado ENUM('pendiente', 'en_proceso', 'enviado', 'fallido', 'omitido') NOT NULL DEFAULT 'pendiente',
    intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ultimo_error VARCHAR(255) NULL,
    enviado_en DATETIME NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_campana_destinatario_telefono (campana_id, telefono_normalizado),
    KEY idx_campana_destinatario_estado (campana_id, estado),
    CONSTRAINT fk_campana_destinatarios_campana
        FOREIGN KEY (campana_id) REFERENCES campanas(id) ON DELETE CASCADE,
    CONSTRAINT fk_campana_destinatarios_contacto
        FOREIGN KEY (contacto_id) REFERENCES contactos(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
