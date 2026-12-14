-- AulaSender — A6: registro de intentos fallidos de inicio de sesion.
-- Aditiva y reejecutable. No toca la tabla usuarios.

-- Solo se guardan los FALLIDOS: un registro de exitos seria informacion de acceso
-- innecesaria (y PII: correo + IP + hora de cada entrada).
--
-- Sin clave foranea hacia usuarios: tiene que poder registrarse el intento sobre
-- un correo que no existe, porque eso es justamente lo que se quiere medir.
--
-- Indices pensados para las tres consultas de conteo (por correo+IP, por correo
-- y por IP), siempre acotadas por ventana de tiempo.
CREATE TABLE IF NOT EXISTS intentos_login (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NULL,
    email VARCHAR(190) NOT NULL,
    ocurrido_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_intentos_login_email_ip (email, ip, ocurrido_en),
    KEY idx_intentos_login_email_fecha (email, ocurrido_en),
    KEY idx_intentos_login_ip_fecha (ip, ocurrido_en),
    KEY idx_intentos_login_fecha (ocurrido_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
