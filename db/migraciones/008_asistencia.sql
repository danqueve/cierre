-- 008 · Asistencia: fichaje de entrada y salida con PIN en una tablet.
--
--  · asis_dispositivos: las tablets autorizadas a fichar (se guarda el hash del token, nunca el token).
--  · asis_marcas: cada toque del PIN. Una marca no dice si es entrada o salida: la entrada del día es la primera
--    marca y la salida es la última (ver includes/asistencia.php). Nunca se borra: se anula con motivo.
--  · asis_config: horario y tolerancia (uno solo para todos).
--  · empleados.pin_hash: hash del PIN de 5 dígitos (único; vacío = el empleado no ficha, se carga a mano).
--  · cierres_semanales.origen: 'fichaje' si la liquidación de jornal salió de las marcas; 'manual' las demás.
--    liquidado_en: cuándo se liquidó, para señalar marcas que llegaron después.
--
-- Requiere la 004 (tipo, empleado_id) y la 003 (empleados). Para el control de semanas cerradas y la
-- anulación con auditoría hacen falta también la 002 y la 006.
-- Todas las tablas nuevas declaran InnoDB y utf8mb4: así no dependen del motor por defecto del servidor (el WAMP
-- local usa MyISAM, que no tiene transacciones ni claves foráneas).

CREATE TABLE asis_dispositivos (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre          VARCHAR(100) NOT NULL,
  token_hash      CHAR(64)     NOT NULL,
  activo          TINYINT(1)   NOT NULL DEFAULT 1,
  ultimo_contacto DATETIME     NULL,
  creado_por      INT          NULL,
  creado_en       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_asis_dispositivos_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE asis_marcas (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid             CHAR(36)     NOT NULL,                 -- lo genera la tablet: un reintento no duplica la marca
  empleado_id      INT UNSIGNED NOT NULL,
  momento          DATETIME     NOT NULL,                 -- hora local (Argentina), sin zona
  origen           ENUM('kiosco','manual') NOT NULL DEFAULT 'kiosco',
  dispositivo_id   INT UNSIGNED NULL,                     -- solo las marcas de la tablet
  recibido_en      DATETIME     NOT NULL,
  demora_seg       INT UNSIGNED NULL,                     -- segundos entre el toque y su llegada (tablet sin internet)
  motivo           VARCHAR(255) NULL,                     -- obligatorio en las marcas cargadas a mano
  usuario_id       INT          NULL,                     -- quién cargó la marca a mano
  anulada          TINYINT(1)   NOT NULL DEFAULT 0,
  anulada_por      INT          NULL,
  anulada_en       DATETIME     NULL,
  motivo_anulacion VARCHAR(255) NULL,
  UNIQUE KEY uq_asis_marcas_uuid (uuid),
  KEY ix_asis_marcas_empleado_momento (empleado_id, momento),
  KEY ix_asis_marcas_momento (momento),
  CONSTRAINT fk_asis_marca_empleado    FOREIGN KEY (empleado_id)    REFERENCES empleados (id),
  CONSTRAINT fk_asis_marca_dispositivo FOREIGN KEY (dispositivo_id) REFERENCES asis_dispositivos (id),
  CONSTRAINT ck_asis_marca_origen CHECK (
    (origen = 'kiosco' AND dispositivo_id IS NOT NULL)
    OR
    (origen = 'manual' AND dispositivo_id IS NULL AND usuario_id IS NOT NULL AND motivo IS NOT NULL AND motivo <> '')
  ),
  CONSTRAINT ck_asis_marca_anulacion CHECK (
    (anulada = 0 AND anulada_por IS NULL AND anulada_en IS NULL AND motivo_anulacion IS NULL)
    OR
    (anulada = 1 AND anulada_por IS NOT NULL AND anulada_en IS NOT NULL AND motivo_anulacion IS NOT NULL AND motivo_anulacion <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE asis_config (
  clave VARCHAR(50)  NOT NULL PRIMARY KEY,
  valor VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO asis_config (clave, valor) VALUES
  ('hora_entrada',   '08:00'),
  ('hora_salida',    '17:00'),
  ('tolerancia_min', '5');

ALTER TABLE empleados
  ADD COLUMN pin_hash CHAR(64) NULL,
  ADD UNIQUE KEY uq_empleados_pin (pin_hash);

ALTER TABLE cierres_semanales
  ADD COLUMN origen       ENUM('manual','fichaje') NOT NULL DEFAULT 'manual',
  ADD COLUMN liquidado_en DATETIME NULL,
  ADD CONSTRAINT ck_cierre_origen CHECK (origen = 'manual' OR (tipo = 'jornal' AND liquidado_en IS NOT NULL));

INSERT INTO schema_migraciones (version, nombre) VALUES ('008', 'asistencia');

-- DESPUÉS DE EJECUTAR: db/verificaciones/migraciones.sql tiene que decir COMPLETA en la 008, y esta consulta da 3:
--   SELECT COUNT(*) FROM asis_config;
