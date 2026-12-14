-- AulaSender — Módulo de aspirantes (2/2): historial de actividades.
-- Aditivo y reejecutable. Depende de 009_aspirantes_carreras.sql (aspirantes)
-- y de 001 (usuarios), ya presentes.

-- Bitácora append-only del seguimiento. La aplicación solo INSERTA aquí:
-- no hay UPDATE ni DELETE en el código del módulo, para que el historial no
-- pueda reescribirse.
--
-- Se usa una tabla propia y no `auditoria` porque esta es narrativa de negocio
-- que consume el personal (línea de tiempo en pantalla), mientras `auditoria` es
-- trazabilidad de seguridad con entidad_id sin clave foránea y detalle JSON
-- libre: consultarla para pintar una cronología sería frágil.
--
-- `tipo` es VARCHAR validado en la capa de servicio, no ENUM, siguiendo el
-- precedente de `auditoria.accion VARCHAR(100)`: los verbos de actividad son lo
-- que más crece y añadir uno no debe requerir migración. El vocabulario vigente
-- se declara en App\Models\AspiranteActividad::TIPOS.
CREATE TABLE IF NOT EXISTS aspirante_actividades (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    aspirante_id BIGINT UNSIGNED NOT NULL,
    tipo VARCHAR(40) NOT NULL,
    detalle VARCHAR(500) NULL,
    -- Solo en tipos que modifican un valor (cambio_estado, autorizacion_*).
    -- Permiten reconstruir la secuencia sin dependencias externas.
    valor_anterior VARCHAR(40) NULL,
    valor_nuevo VARCHAR(40) NULL,
    creado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_aspirante_actividades_aspirante (aspirante_id, creado_en),
    KEY idx_aspirante_actividades_tipo (tipo, creado_en),
    KEY idx_aspirante_actividades_usuario (creado_por, creado_en),
    CONSTRAINT fk_aspirante_actividades_aspirante
        FOREIGN KEY (aspirante_id) REFERENCES aspirantes(id) ON DELETE CASCADE,
    CONSTRAINT fk_aspirante_actividades_usuario
        FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
