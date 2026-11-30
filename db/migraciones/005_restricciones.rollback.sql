-- Rollback de 005. Revisar primero el estado de la base y retirar las
-- restricciones que dependan de estos índices antes de ejecutarlo.
-- Usa DROP CONSTRAINT (estándar): funciona en MySQL 8.0.19 o superior y en MariaDB 10.2 o superior.
-- (DROP CHECK existe solo en MySQL y falla en MariaDB.)

-- Primero cierres_semanales, que es la tabla que puede fallar: así un error no deja la reversa a medias.
-- Las claves foráneas de la 004 (zona_id y empleado_id) quedaron apoyadas en los índices únicos de la 005; antes de
-- borrarlos hay que dejar un índice común en cada columna, en el mismo ALTER, o la base rechaza el cambio (error 1553).
ALTER TABLE cierres_semanales
  ADD INDEX fk_cierre_zona (zona_id),
  ADD INDEX fk_cierre_empleado (empleado_id),
  DROP CONSTRAINT ck_cierre_tipo_coherente,
  DROP CONSTRAINT ck_cierre_vigencia,
  DROP CONSTRAINT ck_cierre_comision_rango,
  DROP CONSTRAINT ck_cierre_importes_no_negativos,
  DROP CONSTRAINT ck_cierre_fecha_lunes,
  DROP INDEX uq_cierre_empleado_semana_vigente,
  DROP INDEX uq_cierre_zona_semana_vigente,
  ADD UNIQUE KEY unique_cierre (zona, fecha_inicio);

ALTER TABLE detalles_diarios
  DROP CONSTRAINT ck_detalle_importes_no_negativos,
  DROP INDEX uq_detalle_cierre_dia;

DELETE FROM schema_migraciones WHERE version = '005';
