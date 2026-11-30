-- Rollback de 006. Guardar primero una copia de seguridad de auditorías y estados semanales.

DROP TABLE semanas_estado;

DELETE FROM schema_migraciones WHERE version = '006';
