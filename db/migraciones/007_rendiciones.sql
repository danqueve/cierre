-- 007 · Registro, verificación y conciliación de rendiciones de cobranzas.
-- Requiere 006. Preparar respaldo y revisar el despliegue antes de aplicarla.

CREATE TABLE rendiciones (
  id                         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cierre_id                  INT          NOT NULL,
  efectivo_rendido           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  transferencias_verificadas DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  esperado_efectivo          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  esperado_transferencias    DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  diferencia                 DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  estado                     VARCHAR(16)   NOT NULL DEFAULT 'pendiente',
  observacion                VARCHAR(255) NULL,
  motivo_conciliacion         VARCHAR(255) NULL,
  registrado_por             INT          NULL,
  registrado_en              DATETIME     NULL,
  conciliada_por             INT          NULL,
  conciliada_en              DATETIME     NULL,
  version                    INT UNSIGNED NOT NULL DEFAULT 0,
  version_cierre             INT          NOT NULL,
  UNIQUE KEY uq_rendicion_cierre (cierre_id),
  KEY ix_rendicion_estado (estado, registrado_en),
  CONSTRAINT fk_rendicion_cierre FOREIGN KEY (cierre_id) REFERENCES cierres_semanales (id),
  CONSTRAINT ck_rendicion_montos_no_negativos
    CHECK (efectivo_rendido >= 0 AND transferencias_verificadas >= 0),
  CONSTRAINT ck_rendicion_estado CHECK (
    (estado = 'pendiente' AND conciliada_por IS NULL AND conciliada_en IS NULL)
    OR
    (estado = 'con_diferencia' AND conciliada_por IS NULL AND conciliada_en IS NULL)
    OR
    (estado = 'conciliada' AND conciliada_por IS NOT NULL AND conciliada_en IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Esta migración NO crea triggers: así no puede fallar por falta de permisos en el hosting.
-- La aplicación detecta sola una conciliación vencida comparando version_cierre con la versión actual del cierre.
-- Hay una defensa extra opcional contra cambios hechos directo en la base: db/opcionales/triggers_rendiciones.sql

INSERT INTO schema_migraciones (version, nombre) VALUES ('007', 'rendiciones');
