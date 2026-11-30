-- Rollback de 007. Guardar primero una copia de rendiciones y auditorías.

-- Si se aplicaron los triggers opcionales (db/opcionales/triggers_rendiciones.sql) hay que quitarlos antes de borrar
-- la tabla: si quedaran, cada alta o cambio de un cierre fallaría. IF EXISTS permite ejecutarlo también si no existen.
DROP TRIGGER IF EXISTS tr_rendicion_detalle_eliminado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_actualizado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_insertado;
DROP TRIGGER IF EXISTS tr_rendicion_cierre_actualizado;
DROP TABLE rendiciones;

DELETE FROM schema_migraciones WHERE version = '007';
