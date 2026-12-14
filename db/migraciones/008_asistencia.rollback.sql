-- Rollback de 008. Guardar primero una copia de asis_marcas y de la auditoría: este archivo BORRA todas las marcas
-- y las tablets registradas, y los PIN de los empleados.
--
-- Las liquidaciones de jornal que salieron de las marcas se conservan (siguen siendo liquidaciones normales);
-- solo pierden la etiqueta de origen.

ALTER TABLE cierres_semanales
  DROP CONSTRAINT ck_cierre_origen,
  DROP COLUMN liquidado_en,
  DROP COLUMN origen;

ALTER TABLE empleados
  DROP INDEX uq_empleados_pin,
  DROP COLUMN pin_hash;

DROP TABLE asis_marcas;
DROP TABLE asis_dispositivos;
DROP TABLE asis_config;

DELETE FROM schema_migraciones WHERE version = '008';
