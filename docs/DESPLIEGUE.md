# Despliegue a producción

Procedimiento para subir el sistema y correr las migraciones sin sorpresas. Todo lo de esta guía se probó con copias de la base en **MySQL 8.4 y en MariaDB 11.4**, y la secuencia completa (migraciones 000 a 007 y consolidación) también sobre una copia con juego de caracteres **utf8mb3**, que es el de la base de producción de este sistema (MySQL 8.0). Lo único que no se corrió es MySQL 8.0 mismo: por eso conviene el ensayo del punto 2 de abajo.

> **¿El sistema ya funciona con las migraciones hasta la 007 y solo vas a sumar el fichaje con tablet?** Andá directo a [Agregar la asistencia](#agregar-la-asistencia-migración-008).

## Antes de empezar

1. **Averiguar el motor y la versión** de la base de producción (phpMyAdmin → pestaña SQL): `SELECT VERSION();`
   Se necesita MySQL 8.0.19 o superior, o MariaDB 10.2 o superior (restricciones `CHECK` y `DROP CONSTRAINT`). Con una versión menor, avisar antes de seguir.
   Conviene averiguar también el juego de caracteres de las tablas (`SELECT table_name, table_collation FROM information_schema.tables WHERE table_schema = DATABASE();`). Las migraciones funcionan con tablas `utf8mb3` y `utf8mb4`.
2. **Ensayo en una copia (recomendado, 10 minutos)**: exportá la base, importala en una base nueva del mismo servidor (por ejemplo `..._ensayo`) y corrí ahí las migraciones 000 a 004 desde phpMyAdmin. Prueba el motor y los cotejamientos reales sin tocar la base en uso. Después borrá la copia.
3. **Respaldo completo** (ver `docs/RESPALDOS.md`): con `scripts/respaldar_base.php` o con phpMyAdmin → Exportar → SQL. Guardarlo fuera del servidor.
4. **No subir al servidor**: `.env` propio de desarrollo, `vendor/`, `tests/`, `db/`, `docs/` y `tablet-android/`. `composer install` es solo para desarrollo. `scripts/` solo si el respaldo se programa en ese servidor.
   (El `.htaccess` bloquea igual `vendor/`, `db/`, `docs/`, `scripts/`, `tests/`, `tablet-android/` y los archivos `.env`, `.sql`, `.md`, pero lo mejor es que no estén.)
5. **Cuentas con contraseña MD5**: ya no pueden ingresar. Seguí el paso 2 de *Cómo subirlo a producción* en `docs/SEGURIDAD.md` antes de subir el código.

## Orden

**Elegí un momento sin carga de datos** (nadie guardando cobranzas ni jornales) desde el paso 1 hasta que termine el 3.

> **El orden importa: primero la base, después el código.** El código nuevo sobre una base sin migrar **falla**: el dashboard y los historiales dan un error fatal porque usan columnas que crea la migración 004. En cambio, el código viejo sigue funcionando sobre la base ya migrada hasta la 004 (las migraciones 000 a 004 solo agregan). Se comprobó pantalla por pantalla en cada etapa.

1. **Migraciones 000 a 004**, en orden, desde `db/migraciones/`. **Parar en el primer error**: no seguir con la siguiente. El sistema viejo sigue andando.
2. **Subir el código nuevo.** Con la base en el esquema 004 todo funciona; *Rendiciones*, *Semanas* y *Asistencia* avisan que falta su migración hasta el paso 4.
3. **Consolidar los cierres sueltos** desde la pantalla *Revisión de datos* (solo admin). Antes de la 005 estas dos consultas tienen que dar 0:
   ```sql
   SELECT COUNT(*) FROM cierres_semanales WHERE vigente = 1 AND WEEKDAY(fecha_inicio) <> 0;
   SELECT COUNT(*) FROM (SELECT tipo, IFNULL(zona_id,0), IFNULL(empleado_id,0), fecha_inicio
                           FROM cierres_semanales WHERE vigente = 1
                          GROUP BY 1,2,3,4 HAVING COUNT(*) > 1) d;
   ```
4. **Migraciones 005, 006, 007 y 008**, en ese orden.
5. **Opcional**: `db/opcionales/triggers_rendiciones.sql`. Es una defensa extra contra cambios hechos directo en la base. Necesita el permiso `TRIGGER`; si falla (por ejemplo, error 1419 en hosting compartido) no pasa nada: el sistema detecta solo una conciliación vencida comparando versiones.
6. **Verificar** (todo debe coincidir):
   ```sql
   SELECT MAX(version) FROM schema_migraciones;   -- 008
   SELECT tipo, SUM(vigente = 1) vigentes, SUM(vigente IS NULL) anulados FROM cierres_semanales GROUP BY tipo;
   SELECT COUNT(*) FROM auditoria;                -- las consolidaciones dejaron su rastro
   ```
7. **Probar por rol** (admin, supervisor, consulta): login, cargar una cobranza, rendición, cierre de semana. Cada rol tiene que ver solo lo que le corresponde (matriz en `docs/SEGURIDAD.md`).
8. **Comprobar los controles de integridad**: correr `db/verificaciones/integridad.sql` (necesita la 008); las filas de CONTROL tienen que dar 0.

Para usar el fichaje con tablet falta además la configuración de la sección siguiente, desde el paso 2.

## Agregar la asistencia (migración 008)

Para un sistema que ya funciona con las migraciones 000 a 007. Suma el fichaje con PIN en una tablet y la liquidación de jornales a partir de esos fichajes. Qué hace cada parte está en `docs/PLAN_ASISTENCIA.md`; cómo se protege, en `docs/SEGURIDAD.md`.

Subirlo no cambia la forma de trabajar: hasta que alguien tenga PIN y fiche, los jornales se cargan como siempre.

### Antes

1. Correr `db/verificaciones/migraciones.sql`: 000 a 007 tienen que decir COMPLETA y la 008, SIN APLICAR.
2. **El sitio tiene que abrir por HTTPS.** Sin HTTPS la clave de la tablet viaja sin cifrar y la pantalla no abre cuando se corta internet. El `.htaccess` manda de `http` a `https`; si la tablet se había activado por `http`, hay que activarla de nuevo.
3. Respaldo completo (`docs/RESPALDOS.md`).
4. Una tablet (o un celular viejo) con Chrome, un navegador de kiosco como Fully Kiosk Browser o la app propia de `tablet-android/` (Android 6 o más), con cargador y wifi.

### Pasos

1. **Base:** importar `db/migraciones/008_asistencia.sql`. Verificar: `migraciones.sql` dice COMPLETA en la 008 y `SELECT COUNT(*) FROM asis_config;` da 3.
2. **Sal de los PIN:** generar un texto al azar
   ```
   php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
   ```
   y agregar al `.env` del servidor la línea `ASIS_PIN_SALT=el_texto_generado`. Guardala junto con la copia del `.env`: si se pierde o se cambia, hay que volver a cargar todos los PIN.
3. **Código:** subir los archivos, incluidas las carpetas nuevas `api/` y `kiosco/`. Ojo con `api/.htaccess`: algunos programas de FTP ocultan los archivos que empiezan con punto.
4. **Comprobar** desde cualquier computadora (en PowerShell usar `curl.exe` y `NUL` en lugar de `/dev/null`):
   ```
   curl -s -o /dev/null -w "%{http_code}" https://tu-sitio/api/estado.php     # 401: la API responde y pide una tablet
   curl -s -o /dev/null -w "%{http_code}" https://tu-sitio/api/_inicio.php    # 403: los archivos internos no se sirven
   curl -s -o /dev/null -w "%{http_code}" https://tu-sitio/kiosco/            # 200: la pantalla de la tablet
   curl -s -o /dev/null -w "%{http_code}" http://tu-sitio/kiosco/             # 301: manda a https
   ```
5. **Asistencia → Ajustes:** no tiene que aparecer el aviso de que falta `ASIS_PIN_SALT`. Cargar horario y tolerancia y dejar marcada *Permitir cargar a mano*.
6. **Catálogos → Empleados:** un PIN de 5 dígitos para cada persona que vaya a fichar. Se le da en persona.
7. **Tablet:**
   - En *Asistencia → Ajustes*, **Activar una tablet**: ponerle nombre y copiar el enlace (se muestra una sola vez).
   - Abrirlo en la tablet. Tiene que quedar la pantalla del reloj con *En línea*.
   - Agregarla a la pantalla principal (o configurar esa dirección en Fully Kiosk) y **fijar la pantalla**, para que no se pueda salir ni cambiar la hora.
   - **O con la app de `tablet-android/`**: el enlace va en `tablet-android/activacion.local` en vez de abrirse en la tablet, y `configurar-tablet.sh` la deja como pantalla de inicio a pantalla completa, sin barra de direcciones. Ver `tablet-android/LEEME.md`.
   - Dejar la hora automática y el cargador puestos, y **no borrar los datos del navegador** ni usar modo incógnito: ahí viven la activación y las marcas que todavía no se enviaron.
   - Si para activarla ingresaste a Cierres desde la misma tablet, cerrá la sesión.
8. **Probar en la tablet:**
   - Fichar con un PIN y verlo en *Asistencia → Hoy*.
   - Cortar el wifi, cerrar la pantalla y volver a abrirla: tiene que abrir igual.
   - Sin wifi, fichar con otra persona; reconectar y ver que la marca llega.
   - **Anular en Fichajes las marcas de prueba**: si quedan, la semana no se puede cerrar.
9. Correr `db/verificaciones/integridad.sql`: las filas de CONTROL tienen que dar 0.

### La prueba en paralelo (dos semanas)

- Se ficha en la tablet y **se sigue cargando y pagando a mano**, como siempre.
- Cada día, mirar *Asistencia → Hoy*: quién no fichó y si la tablet perdió conexión.
- En *Fichajes*, las marcas *con demora* tardaron más de 5 minutos en llegar: confirmar que ese día faltó internet.
- Al terminar la semana, antes de pagar, comparar las horas de *Fichajes* (o su CSV) con las que se van a cargar. Corregir en Fichajes lo que falte o sobre y anotar cada diferencia y su causa.
- Antes de cerrar la semana, quien fichó tiene que tener su liquidación cargada o sus marcas anuladas; si no, el cierre se bloquea.
- Cuando las dos semanas coincidan, desmarcar *Permitir cargar a mano* en Ajustes. Desde ahí se usa el botón **Liquidar** de Fichajes, a partir del sábado.

### Si hay que volver atrás

De menos a más:

1. Seguir cargando a mano: no hace falta tocar nada mientras la opción siga marcada.
2. Dar de baja la tablet en Ajustes: deja de fichar.
3. Volver al código anterior. Funciona con la 008 puesta, así que no hace falta revertir la base.
4. `008_asistencia.rollback.sql`: **borra las marcas, las tablets y los PIN**. Respaldo antes. Las liquidaciones hechas desde fichajes quedan como liquidaciones comunes. El código actual también funciona sin la 008: solo las pantallas de Asistencia avisan que falta.

### Qué está probado

Con copias descartables en MySQL 8.4 y MariaDB 11.4 y tablas `utf8mb3`: aplicar la 008, revertirla y volver a aplicarla; el código nuevo sin ella y el anterior con ella (ingresar, cargar, editar, anular y restaurar un jornal, y guardar un empleado); y respaldar y restaurar con marcas cargadas. Con el Apache local: las respuestas 401, 403 y 200 del paso 4. En Chrome sin ventana: la pantalla de la tablet abre sin internet, ficha y envía la marca al volver la conexión. **Sin probar:** MySQL 8.0, una tablet real y el sitio por HTTPS.

## Cómo correr los scripts

- **phpMyAdmin → Importar** (usa utf8mb4).
- **Línea de comandos**: `mysql --default-character-set=utf8mb4 nombre_base < archivo.sql`.
  En Windows, sin esa opción el cliente usa la página de códigos de la consola y las restricciones quedan con otro juego de caracteres.

## Volver atrás

Cada migración tiene su `.rollback.sql`. Se corren en **orden inverso** (008, 007, 006…) y siempre con respaldo previo. La de la 008 borra datos: ver [Si hay que volver atrás](#si-hay-que-volver-atrás).
Los triggers opcionales se quitan con `db/opcionales/triggers_rendiciones.rollback.sql` (el rollback de la 007 también los quita si existen).
Tras revertir y volver a aplicar la 005 quedan dos índices comunes de más (`fk_cierre_zona` y `fk_cierre_empleado`): son inofensivos.

## Qué no depende del motor

- Las rendiciones se guardan con `INSERT`/`UPDATE` explícitos (no `ON DUPLICATE KEY UPDATE … AS alias`, que MariaDB no acepta).
- El chequeo de cierre de semana compara versiones: no necesita triggers.
- Renombrar una zona o un empleado en *Catálogos* actualiza también el nombre guardado en sus cierres, para que el historial no quede partido.
- Los cruces por nombre de la migración 004 convierten la columna a `utf8mb4` antes de comparar (`CONVERT(... USING utf8mb4) COLLATE utf8mb4_unicode_ci`). Aplicar `COLLATE` directo a una columna `utf8mb3` da el error 1253.
- Los textos libres (conceptos, motivos, nombres de catálogo) no admiten emojis ni otros caracteres de 4 bytes: `limpiar_texto()` los quita antes de guardar. Con columnas `utf8mb3` y el modo SQL estricto que usa el sistema, un emoji haría fallar todo el guardado (error 1366). Los acentos y la ñ no se tocan.
