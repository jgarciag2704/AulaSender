-- AulaSender — Módulo de aspirantes (1/2): catálogo de carreras y registro de aspirantes.
-- Aditivo: no altera tablas de fases anteriores ni toca `contactos`.
-- Reejecutable: CREATE TABLE IF NOT EXISTS + INSERT IGNORE (idem 001/002/004/005).
-- Motor: MySQL 8.0, InnoDB, utf8mb4.

-- Catálogo formal de carreras. Resuelve el hueco auditado en la Fase 1: hoy
-- `contactos.carrera` es texto libre y no existe ninguna tabla de carreras.
-- La colación utf8mb4_unicode_ci ya es insensible a mayúsculas y a acentos, así
-- que un UNIQUE sobre `nombre` basta para impedir «Diseño Gráfico» y
-- «diseno grafico» como filas separadas; no se duplica en una columna
-- «normalizada» porque crearía dos verdades sobre la misma restricción.
CREATE TABLE IF NOT EXISTS carreras (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    orden SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_carreras_nombre (nombre),
    KEY idx_carreras_activo_orden (activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Semilla del catálogo. Nombres literales del formato en papel y del documento
-- de arquitectura (incluye «Psicólogo General» tal como se especificó).
-- Los tres primeros espacios del ENUM no se reutilizan de `contactos`: no hay
-- backfill de texto libre en esta etapa (riesgo R11 del diseño).
INSERT IGNORE INTO carreras (nombre, orden) VALUES
    ('Diseño Gráfico', 1),
    ('Arquitectura', 2),
    ('Derecho', 3),
    ('Administración de Empresas', 4),
    ('Ingeniería en Computación', 5),
    ('Ingeniería Industrial Administrativa', 6),
    ('Psicólogo General', 7),
    ('Pedagogía', 8),
    ('Desarrollo de Negocios', 9),
    ('Negocios Internacionales', 10),
    ('Comunicación', 11),
    ('Mercadotecnia', 12),
    ('Contaduría', 13);

-- Aspirantes: personas interesadas en ingresar. Separadas de `contactos` a
-- propósito: `Campana::preparar()` selecciona `FROM contactos`, así que una
-- fila extra en esa tabla entraría automáticamente en toda campaña sin filtros.
CREATE TABLE IF NOT EXISTS aspirantes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    escuela_procedencia VARCHAR(150) NULL,
    -- Se conservan los dos teléfonos, igual que `contactos`: el original es la
    -- evidencia de lo que dijo la persona; el normalizado es la clave de negocio.
    telefono_original VARCHAR(64) NOT NULL,
    telefono_normalizado VARCHAR(20) NOT NULL,
    -- sha256(nombre plegado + '|' + telefono E.164). Se calcula en PHP
    -- (App\Services\MarcaCaptura) para que el plegado de acentos sea idéntico
    -- en cualquier plataforma; no se usa GENERATED para no depender de la
    -- función de colación del servidor.
    marca_captura CHAR(64) NOT NULL,
    estado ENUM(
        'nuevo', 'contactado', 'interesado', 'pendiente_seguimiento',
        'inscrito', 'no_interesado'
    ) NOT NULL DEFAULT 'nuevo',
    -- Cola de trabajo manual. No es un recordatorio automático: el proyecto no
    -- tiene scheduler (README lo declara) y esta etapa no debe añadir uno.
    proxima_accion_at DATETIME NULL,
    -- Consentimiento para WhatsApp. Explícito y separado del alta: NINGUN
    -- estado comercial implica autorización, y los registros históricos no
    -- pueden inferirla (la base `contactos` no tiene columna de consentimiento).
    autorizacion_whatsapp ENUM('no_autorizado', 'autorizado', 'revocada')
        NOT NULL DEFAULT 'no_autorizado',
    autorizacion_fecha DATETIME NULL,
    autorizacion_medio ENUM('verbal', 'escrito', 'sistema') NULL,
    autorizacion_usuario_id BIGINT UNSIGNED NULL,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- ÍNDICE, no UNIQUE: compartir teléfono es legítimo (familias, el mismo
    -- aspirante en dos eventos). La UNIQUE con `punto_captacion_id` no se crea
    -- aquí porque esa columna aún no existe y MySQL admite N NULL en un UNIQUE,
    -- lo que daría una falsa sensación de control (decisión D3 del alcance).
    -- La detección de duplicados vive en la capa de servicio.
    KEY idx_aspirantes_marca (marca_captura),
    KEY idx_aspirantes_telefono (telefono_normalizado),
    KEY idx_aspirantes_nombre (nombre),
    KEY idx_aspirantes_estado_fecha (estado, creado_en),
    KEY idx_aspirantes_proxima (proxima_accion_at),
    KEY idx_aspirantes_autorizacion (autorizacion_whatsapp),
    KEY idx_aspirantes_creado_por (creado_por),
    CONSTRAINT fk_aspirantes_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_aspirantes_usuario_autorizacion
        FOREIGN KEY (autorizacion_usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Selección múltiple de carreras de interés (muchos a muchos).
-- ON DELETE CASCADE: la relación pierde sentido sin el aspirante.
-- Carrera con RESTRICT: retirar una carrera del catálogo jamás debe borrar la
-- evidencia de interés (contraste deliberado con `contactos`, sin catálogo).
CREATE TABLE IF NOT EXISTS aspirante_carreras (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    aspirante_id BIGINT UNSIGNED NOT NULL,
    carrera_id BIGINT UNSIGNED NOT NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_aspirante_carrera (aspirante_id, carrera_id),
    KEY idx_aspirante_carreras_carrera (carrera_id, aspirante_id),
    CONSTRAINT fk_aspirante_carreras_aspirante
        FOREIGN KEY (aspirante_id) REFERENCES aspirantes(id) ON DELETE CASCADE,
    CONSTRAINT fk_aspirante_carreras_carrera
        FOREIGN KEY (carrera_id) REFERENCES carreras(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
