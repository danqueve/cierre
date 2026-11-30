-- Reversa de 002 (borra el registro de auditoría)
DROP TABLE IF EXISTS auditoria;
DELETE FROM schema_migraciones WHERE version = '002';
