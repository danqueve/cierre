-- 004 · Tipo de cierre, vigencia, trazabilidad y datos obligatorios.
--
--  · tipo: 'cobranza' o 'jornal'. Hasta ahora se deducía de valor_hora > 0.
--  · zona_id / empleado_id: enlazan cada cierre con su fila de catálogo (la columna zona sigue guardando el nombre).
--  · vigente: 1 = activo, NULL = anulado (así una clave única futura admite varios anulados).
--  · creado_por / actualizado_*: quién cargó y modificó. version: para detectar ediciones simultáneas.
--  · cruza_medianoche: marca explícita de los turnos que terminan al día siguiente.
--  · Los importes pasan a NOT NULL DEFAULT 0.00.
--
-- Requiere haber aplicado la 003. Subir el código nuevo junto con esta migración.
-- Ojo con los juegos de caracteres: las tablas existentes pueden ser utf8mb3 (por ejemplo, en una base cuyo juego
-- por defecto es utf8mb3) o utf8mb4 con otra colación que la de los catálogos nuevos. Por eso los cruces por nombre
-- convierten la columna a utf8mb4 y fuerzan COLLATE utf8mb4_unicode_ci: aplicar COLLATE directo a una columna
-- utf8mb3 da el error 1253.

ALTER TABLE cierres_semanales
  ADD COLUMN tipo             ENUM('cobranza','jornal') NOT NULL DEFAULT 'cobranza' AFTER id,
  ADD COLUMN zona_id          INT UNSIGNED NULL AFTER zona,
  ADD COLUMN empleado_id      INT UNSIGNED NULL AFTER zona_id,
  ADD COLUMN vigente          TINYINT(1)   NULL DEFAULT 1,
  ADD COLUMN anulado_en       DATETIME     NULL,
  ADD COLUMN anulado_por      INT          NULL,
  ADD COLUMN motivo_anulacion VARCHAR(255) NULL,
  ADD COLUMN creado_por       INT          NULL,
  ADD COLUMN actualizado_por  INT          NULL,
  ADD COLUMN actualizado_en   DATETIME     NULL,
  ADD COLUMN version          INT          NOT NULL DEFAULT 0;

-- Relleno de los cierres existentes
UPDATE cierres_semanales SET tipo = 'jornal' WHERE IFNULL(valor_hora, 0) > 0;

UPDATE cierres_semanales c
  JOIN zonas z ON z.nombre = CONVERT(c.zona USING utf8mb4) COLLATE utf8mb4_unicode_ci
   SET c.zona_id = z.id
 WHERE c.tipo = 'cobranza';

UPDATE cierres_semanales c
  JOIN empleados e ON e.nombre = CONVERT(c.zona USING utf8mb4) COLLATE utf8mb4_unicode_ci
   SET c.empleado_id = e.id
 WHERE c.tipo = 'jornal';

-- Importes obligatorios (los NULL pasan a 0)
UPDATE cierres_semanales SET saldo_favor        = 0 WHERE saldo_favor        IS NULL;
UPDATE cierres_semanales SET descuento_creditos = 0 WHERE descuento_creditos IS NULL;
UPDATE cierres_semanales SET valor_hora         = 0 WHERE valor_hora         IS NULL;
ALTER TABLE cierres_semanales
  MODIFY saldo_favor        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  MODIFY descuento_creditos DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  MODIFY valor_hora         DECIMAL(10,2) NOT NULL DEFAULT 0.00;

UPDATE detalles_diarios SET efectivo      = 0 WHERE efectivo      IS NULL;
UPDATE detalles_diarios SET transferencia = 0 WHERE transferencia IS NULL;
UPDATE detalles_diarios SET gasto_monto   = 0 WHERE gasto_monto   IS NULL;
ALTER TABLE detalles_diarios
  ADD COLUMN cruza_medianoche TINYINT(1) NOT NULL DEFAULT 0,
  MODIFY efectivo      DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  MODIFY transferencia DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  MODIFY gasto_monto   DECIMAL(10,2) NOT NULL DEFAULT 0.00;

-- Hasta hoy una salida anterior a la entrada se liquidó como turno nocturno (+24 h): se conserva esa lectura
-- para no cambiar ningún recibo. La Fase 2 deja revisar estos casos uno por uno.
UPDATE detalles_diarios
   SET cruza_medianoche = 1
 WHERE hora_entrada IS NOT NULL AND hora_salida IS NOT NULL AND hora_salida < hora_entrada;

ALTER TABLE cierres_semanales
  ADD INDEX ix_cierres_tipo_fecha (tipo, fecha_inicio),
  ADD CONSTRAINT fk_cierre_zona     FOREIGN KEY (zona_id)     REFERENCES zonas (id),
  ADD CONSTRAINT fk_cierre_empleado FOREIGN KEY (empleado_id) REFERENCES empleados (id);

INSERT INTO schema_migraciones (version, nombre) VALUES ('004', 'cierres_columnas');

-- DESPUÉS DE EJECUTAR, estas consultas tienen que dar 0:
--   SELECT COUNT(*) FROM cierres_semanales WHERE (tipo = 'cobranza' AND zona_id IS NULL) OR (tipo = 'jornal' AND empleado_id IS NULL);
--   SELECT COUNT(*) FROM cierres_semanales WHERE tipo = 'jornal' AND valor_hora = 0;
--   SELECT COUNT(*) FROM cierres_semanales WHERE tipo = 'cobranza' AND valor_hora > 0;
