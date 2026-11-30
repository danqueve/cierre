-- 002 · Registro de auditoría: quién hizo qué, cuándo, con qué datos antes y después.
-- La aplicación solo agrega filas: nunca modifica ni borra registros de esta tabla.
-- antes/despues guardan JSON como texto (LONGTEXT) para funcionar también en MySQL antiguos.
-- Sin clave foránea a usuarios a propósito: se guarda una copia del nombre porque los usuarios se pueden borrar.

CREATE TABLE auditoria (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id     INT          NULL,
  usuario_nombre VARCHAR(50)  NULL,
  accion         VARCHAR(40)  NOT NULL,
  entidad        VARCHAR(40)  NOT NULL,
  entidad_id     INT          NULL,
  antes          LONGTEXT     NULL,
  despues        LONGTEXT     NULL,
  motivo         VARCHAR(255) NULL,
  ip             VARCHAR(45)  NULL,
  creado_en      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_aud_entidad (entidad, entidad_id, creado_en),
  KEY ix_aud_usuario (usuario_id, creado_en),
  KEY ix_aud_fecha (creado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_migraciones (version, nombre) VALUES ('002', 'auditoria');
