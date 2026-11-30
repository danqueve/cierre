-- Reversa de 003 (si ya aplicaste la 004, corré primero la reversa de la 004)
DROP TABLE IF EXISTS empleados;
DROP TABLE IF EXISTS zonas;
DELETE FROM schema_migraciones WHERE version = '003';
