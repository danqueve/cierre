-- 000 · Control de versiones del esquema
-- Registra qué migraciones ya se aplicaron, para que el sistema avise si falta alguna.

CREATE TABLE IF NOT EXISTS schema_migraciones (
  version     CHAR(3)      NOT NULL PRIMARY KEY,
  nombre      VARCHAR(80)  NOT NULL,
  aplicada_en DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_migraciones (version, nombre) VALUES ('000', 'schema_migraciones');
