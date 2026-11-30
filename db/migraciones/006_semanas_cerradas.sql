-- 006 · Control de semanas abiertas y cerradas.

CREATE TABLE semanas_estado (
  fecha_inicio       DATE         NOT NULL PRIMARY KEY,
  estado             VARCHAR(8)   NOT NULL DEFAULT 'abierta',
  cerrada_por        INT          NULL,
  cerrada_en         DATETIME     NULL,
  reabierta_por      INT          NULL,
  reabierta_en       DATETIME     NULL,
  motivo_reapertura  VARCHAR(255) NULL,
  version            INT UNSIGNED NOT NULL DEFAULT 0,
  KEY ix_semanas_estado (estado, fecha_inicio),
  CONSTRAINT ck_semana_estado_lunes CHECK (WEEKDAY(fecha_inicio) = 0),
  CONSTRAINT ck_semana_estado_valido CHECK (
    (estado = 'cerrada'
      AND cerrada_por IS NOT NULL AND cerrada_en IS NOT NULL
      AND reabierta_por IS NULL AND reabierta_en IS NULL AND motivo_reapertura IS NULL)
    OR
    (estado = 'abierta'
      AND (
        (cerrada_por IS NULL AND cerrada_en IS NULL AND reabierta_por IS NULL AND reabierta_en IS NULL AND motivo_reapertura IS NULL)
        OR
        (cerrada_por IS NOT NULL AND cerrada_en IS NOT NULL
          AND reabierta_por IS NOT NULL AND reabierta_en IS NOT NULL AND motivo_reapertura IS NOT NULL)
      ))
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_migraciones (version, nombre) VALUES ('006', 'semanas_cerradas');
