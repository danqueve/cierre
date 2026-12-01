# Despliegue a producción

Procedimiento para subir el sistema y correr las migraciones sin sorpresas. Todo lo de esta guía se probó con una copia de la base local en **MySQL 8.4 y en MariaDB 11.4**.

## Antes de empezar

1. **Averiguar el motor y la versión** de la base de producción (phpMyAdmin → pestaña SQL): `SELECT VERSION();`
   Se necesita MySQL 8.0.19 o superior, o MariaDB 10.2 o superior (restricciones `CHECK` y `DROP CONSTRAINT`). Con una versión menor, avisar antes de seguir.
2. **Respaldo completo** (ver `docs/RESPALDOS.md`): con `scripts/respaldar_base.php` o con phpMyAdmin → Exportar → SQL. Guardarlo fuera del servidor.
3. **No subir al servidor**: `.env` propio de desarrollo, `vendor/`, `tests/`, `db/` y `docs/`. `composer install` es solo para desarrollo. `scripts/` solo si el respaldo se programa en ese servidor.
   (El `.htaccess` bloquea igual `vendor/`, `db/`, `docs/`, `scripts/`, `tests/` y los archivos `.env`, `.sql`, `.md`, pero lo mejor es que no estén.)
4. **Cuentas con contraseña MD5**: ya no pueden ingresar. Seguí el paso 2 de *Cómo subirlo a producción* en `docs/SEGURIDAD.md` antes de subir el código.

## Orden

1. **Subir el código.** Funciona con la base vieja: las pantallas nuevas muestran un aviso hasta que corre su migración.
2. **Migraciones 000 a 004**, en orden, desde `db/migraciones/`. **Parar en el primer error**: no seguir con la siguiente.
3. **Consolidar los cierres sueltos** desde la pantalla *Revisión de datos* (solo admin). Antes de la 005 estas dos consultas tienen que dar 0:
   ```sql
   SELECT COUNT(*) FROM cierres_semanales WHERE vigente = 1 AND WEEKDAY(fecha_inicio) <> 0;
   SELECT COUNT(*) FROM (SELECT tipo, IFNULL(zona_id,0), IFNULL(empleado_id,0), fecha_inicio
                           FROM cierres_semanales WHERE vigente = 1
                          GROUP BY 1,2,3,4 HAVING COUNT(*) > 1) d;
   ```
4. **Migraciones 005, 006 y 007**, en ese orden.
5. **Opcional**: `db/opcionales/triggers_rendiciones.sql`. Es una defensa extra contra cambios hechos directo en la base. Necesita el permiso `TRIGGER`; si falla (por ejemplo, error 1419 en hosting compartido) no pasa nada: el sistema detecta solo una conciliación vencida comparando versiones.
6. **Verificar** (todo debe coincidir):
   ```sql
   SELECT MAX(version) FROM schema_migraciones;   -- 007
   SELECT tipo, SUM(vigente = 1) vigentes, SUM(vigente IS NULL) anulados FROM cierres_semanales GROUP BY tipo;
   SELECT COUNT(*) FROM auditoria;                -- las consolidaciones dejaron su rastro
   ```
7. **Probar por rol** (admin, supervisor, consulta): login, cargar una cobranza, rendición, cierre de semana. Cada rol tiene que ver solo lo que le corresponde (matriz en `docs/SEGURIDAD.md`).
8. **Comprobar los controles de integridad**: correr `db/verificaciones/integridad.sql`; las filas de CONTROL tienen que dar 0.

## Cómo correr los scripts

- **phpMyAdmin → Importar** (usa utf8mb4).
- **Línea de comandos**: `mysql --default-character-set=utf8mb4 nombre_base < archivo.sql`.
  En Windows, sin esa opción el cliente usa la página de códigos de la consola y las restricciones quedan con otro juego de caracteres.

## Volver atrás

Cada migración tiene su `.rollback.sql`. Se corren en **orden inverso** (007, 006, 005…) y siempre con respaldo previo.
Los triggers opcionales se quitan con `db/opcionales/triggers_rendiciones.rollback.sql` (el rollback de la 007 también los quita si existen).
Tras revertir y volver a aplicar la 005 quedan dos índices comunes de más (`fk_cierre_zona` y `fk_cierre_empleado`): son inofensivos.

## Qué no depende del motor

- Las rendiciones se guardan con `INSERT`/`UPDATE` explícitos (no `ON DUPLICATE KEY UPDATE … AS alias`, que MariaDB no acepta).
- El chequeo de cierre de semana compara versiones: no necesita triggers.
- Renombrar una zona o un empleado en *Catálogos* actualiza también el nombre guardado en sus cierres, para que el historial no quede partido.
