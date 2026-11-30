-- 001 · Seguridad: usuario único, cambio de contraseña obligatorio, último ingreso
--       y registro de intentos de login (límite de intentos).
--
-- ANTES DE EJECUTAR esta consulta tiene que devolver 0 filas:
--   SELECT username, COUNT(*) FROM usuarios GROUP BY username HAVING COUNT(*) > 1;

ALTER TABLE usuarios
  ADD UNIQUE KEY uq_usuarios_username (username),
  ADD COLUMN debe_cambiar_password TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN ultimo_login DATETIME NULL;

-- Las contraseñas guardadas con MD5 (32 caracteres) se cambian en el próximo ingreso
UPDATE usuarios SET debe_cambiar_password = 1 WHERE CHAR_LENGTH(password) = 32;

CREATE TABLE login_intentos (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username  VARCHAR(50)  NOT NULL,
  ip        VARCHAR(45)  NOT NULL,
  exito     TINYINT(1)   NOT NULL DEFAULT 0,
  creado_en DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_login_usuario (username, creado_en),
  KEY ix_login_ip (ip, creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_migraciones (version, nombre) VALUES ('001', 'seguridad');
