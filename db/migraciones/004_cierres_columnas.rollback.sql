-- Reversa de 004
ALTER TABLE cierres_semanales
  DROP FOREIGN KEY fk_cierre_zona,
  DROP FOREIGN KEY fk_cierre_empleado;

ALTER TABLE cierres_semanales
  DROP INDEX ix_cierres_tipo_fecha,
  DROP COLUMN version,
  DROP COLUMN actualizado_en,
  DROP COLUMN actualizado_por,
  DROP COLUMN creado_por,
  DROP COLUMN motivo_anulacion,
  DROP COLUMN anulado_por,
  DROP COLUMN anulado_en,
  DROP COLUMN vigente,
  DROP COLUMN empleado_id,
  DROP COLUMN zona_id,
  DROP COLUMN tipo,
  MODIFY saldo_favor        DECIMAL(10,2) NULL DEFAULT 0.00,
  MODIFY descuento_creditos DECIMAL(10,2) NULL DEFAULT 0.00,
  MODIFY valor_hora         DECIMAL(10,2) NULL DEFAULT 0.00;

ALTER TABLE detalles_diarios
  DROP COLUMN cruza_medianoche,
  MODIFY efectivo      DECIMAL(10,2) NULL DEFAULT 0.00,
  MODIFY transferencia DECIMAL(10,2) NULL DEFAULT 0.00,
  MODIFY gasto_monto   DECIMAL(10,2) NULL DEFAULT 0.00;

DELETE FROM schema_migraciones WHERE version = '004';
