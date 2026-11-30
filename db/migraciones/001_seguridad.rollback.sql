-- Reversa de 001
DROP TABLE IF EXISTS login_intentos;
ALTER TABLE usuarios
  DROP INDEX uq_usuarios_username,
  DROP COLUMN debe_cambiar_password,
  DROP COLUMN ultimo_login;
DELETE FROM schema_migraciones WHERE version = '001';
