-- 005 · Restricciones de integridad para semanas, cierres y días.
--
-- PRECONDICIONES: completar Fase 2 y comprobar que las consultas de validación
-- del plan devuelvan cero antes de ejecutar. Probar primero en una copia local.
-- Requiere 004; no ejecutar mientras haya cierres vigentes fuera de lunes ni
-- más de un cierre vigente por entidad y semana.

ALTER TABLE cierres_semanales
  DROP INDEX unique_cierre,
  ADD UNIQUE KEY uq_cierre_zona_semana_vigente (zona_id, fecha_inicio, vigente),
  ADD UNIQUE KEY uq_cierre_empleado_semana_vigente (empleado_id, fecha_inicio, vigente),
  ADD CONSTRAINT ck_cierre_fecha_lunes CHECK (vigente IS NULL OR WEEKDAY(fecha_inicio) = 0),
  ADD CONSTRAINT ck_cierre_importes_no_negativos
    CHECK (saldo_favor >= 0 AND descuento_creditos >= 0 AND valor_hora >= 0),
  ADD CONSTRAINT ck_cierre_comision_rango
    CHECK (porcentaje_comision >= 0 AND porcentaje_comision <= 100),
  ADD CONSTRAINT ck_cierre_vigencia CHECK (vigente = 1 OR vigente IS NULL),
  ADD CONSTRAINT ck_cierre_tipo_coherente CHECK (
    (tipo = 'cobranza' AND zona_id IS NOT NULL AND empleado_id IS NULL AND valor_hora = 0)
    OR
    (tipo = 'jornal' AND empleado_id IS NOT NULL AND zona_id IS NULL AND valor_hora > 0)
  );

ALTER TABLE detalles_diarios
  ADD UNIQUE KEY uq_detalle_cierre_dia (cierre_id, dia_semana),
  ADD CONSTRAINT ck_detalle_importes_no_negativos
    CHECK (efectivo >= 0 AND transferencia >= 0 AND gasto_monto >= 0);

INSERT INTO schema_migraciones (version, nombre) VALUES ('005', 'restricciones');
