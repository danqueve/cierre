# Respaldos y prueba de restauración

Todo lo que importa del sistema (cobranzas, jornales, fichajes, rendiciones, auditoría y usuarios) vive en **una sola base de datos**. Si se pierde o se daña, no hay forma de reconstruirla desde el código. Un respaldo que nunca se probó restaurando es una suposición, no un respaldo: por eso esta guía incluye una **prueba de restauración trimestral**.

## Reglas

| Tema | Regla |
|---|---|
| Frecuencia | Un respaldo por día. Además, uno manual **antes de cada migración** y **antes de cerrar una semana** si se hicieron correcciones grandes. |
| Retención | Los últimos 14 respaldos diarios en el servidor (el script lo hace solo) y, fuera del servidor, uno por mes durante un año como mínimo. |
| Dónde | **Fuera de la carpeta web** y, al menos una copia, **fuera del servidor** (otra computadora, disco externo o almacenamiento en la nube). Un respaldo que está en el mismo lugar que la base se pierde junto con ella. |
| Quién puede verlos | Solo administradores. Contienen importes, nombres y los hashes de las contraseñas y de los PIN. La carpeta se crea con permiso solo del dueño (`0700`) y los archivos con `0600`. |
| Qué no incluyen | Los archivos del sitio y el `.env` (que tiene la contraseña de la base y la sal de los PIN: sin esa sal, los PIN restaurados no sirven). El sitio se vuelve a subir desde git; el `.env` se guarda aparte, en un lugar seguro. |

## Opciones según el hosting

Elegí la que el hosting permita. Pueden combinarse.

1. **Respaldos del panel del hosting.** Si el plan los ofrece, confirmá tres cosas: cada cuánto se hacen, cuántos días se conservan y que incluyan la **base de datos** (no solo los archivos). No reemplazan a la prueba de restauración.
2. **El script del sistema** (`scripts/respaldar_base.php`), programado con cron o con el Programador de tareas de Windows. Usa solo PHP y PDO: no necesita `mysqldump` ni `exec()`, que muchos hostings compartidos bloquean.
3. **phpMyAdmin → Exportar → SQL** (método *Personalizado*, todas las tablas, con estructura y datos). Sirve como manual de emergencia; hay que acordarse de hacerlo.

## El script de respaldo

```
php scripts/respaldar_base.php --destino=/ruta/fuera/del/sitio [--conservar=14] [--sin-triggers]
```

- Lee la conexión del `.env`, igual que el sistema.
- Se niega a escribir dentro de la carpeta del sitio (el respaldo se podría descargar por web).
- Toma todas las tablas **del mismo instante** (lectura consistente), aunque alguien esté cargando datos.
- Guarda un archivo `cierres_AAAAMMDD_HHMMSS.sql.gz` y, antes de darlo por bueno, lo vuelve a leer completo y compara las filas escritas con las de la base. Si algo no coincide, lo descarta y avisa; nunca deja un archivo a medias.
- Borra los respaldos más viejos de esa carpeta (solo los que llevan ese nombre) y conserva los últimos `--conservar`.
- Incluye estructura, datos, restricciones y triggers. **No incluye** vistas, procedimientos ni eventos (el sistema no los usa; avisa si hubiera vistas).
- Por web no se puede ejecutar: la carpeta `scripts/` está bloqueada y el script corta si no corre por consola.

### Programarlo

Linux (cron del hosting o del servidor), todos los días a las 2:15:

```
15 2 * * * /usr/bin/php /ruta/al/sitio/scripts/respaldar_base.php --destino=/ruta/fuera/del/sitio/respaldos --conservar=14 >> /ruta/fuera/del/sitio/respaldos/respaldo.log 2>&1
```

Windows (Programador de tareas): acción *Iniciar un programa* → `C:\ruta\php\php.exe`, argumentos `scripts\respaldar_base.php --destino=D:\respaldos\cierres`, carpeta de inicio la del sitio.

Revisá el archivo de registro de vez en cuando: un cron que falla en silencio es el problema más común. Cada tanto, copiá la carpeta de respaldos a un lugar fuera del servidor.

## Prueba de restauración (cada 3 meses)

La prueba **nunca se hace sobre la base en uso**: se restaura en una base nueva y vacía, y se la borra al terminar.

1. Elegí el respaldo más reciente y copialo a una computadora de confianza.
2. Creá una base nueva y vacía con cotejamiento `utf8mb4` (por ejemplo `cierres_prueba_restauracion`).
3. Importala:
   - phpMyAdmin → la base nueva → *Importar* (acepta `.sql.gz`; si el archivo supera el límite de subida, descomprimilo y partilo, o usá la línea de comandos), o
   - `gunzip -c cierres_AAAAMMDD_HHMMSS.sql.gz | mysql --default-character-set=utf8mb4 cierres_prueba_restauracion`
4. Verificá que cada tabla tenga las filas que declara el respaldo:
   ```
   php scripts/respaldar_base.php --verificar=/ruta/cierres_AAAAMMDD_HHMMSS.sql.gz --base=cierres_prueba_restauracion
   ```
   Tiene que terminar con *"la restauración coincide con el respaldo"*.
5. Corré `db/verificaciones/integridad.sql` sobre la base restaurada. Todas las filas de **CONTROL** tienen que dar `0` (el archivo necesita la migración 008; para un respaldo anterior, usá la versión del archivo de esa fecha). En **PARA REVISAR**, comparalas con las de la base de origen (versión del esquema, cantidad de cobranzas, jornales y usuarios, total cobrado): tienen que ser iguales.
6. Opcional, pero es la prueba real: en una copia local del sitio, apuntá el `.env` a la base restaurada, ingresá y abrí el historial de un mes y una liquidación.
7. Borrá la base de prueba y el archivo descargado.
8. Anotá en un lugar propio la fecha, qué respaldo usaste y el resultado. Si algo no coincidió, **no sigas con la rutina como si nada**: averiguá por qué antes de la próxima semana.

Al desarrollar el script se comprobó que el respaldo se restaura idéntico (mismas filas y mismo contenido tabla por tabla, con sus restricciones y triggers) en MySQL 8.4 y en MariaDB 11.4.

## Si hay que restaurar de verdad

1. Poné el sitio fuera de servicio (renombrá `index.php` o agregá un aviso en el `.htaccess`) para que nadie cargue datos mientras tanto.
2. Antes de tocar nada, sacá un respaldo de lo que haya, aunque esté dañado: puede servir para recuperar lo último cargado.
3. Restaurá el respaldo elegido en una base **nueva** (pasos 2 a 5 de la prueba).
4. Con la base verificada, apuntá el `.env` de producción a ella (o, si el hosting lo exige, importá sobre la base original **ya vaciada**).
5. Probá el ingreso por cada rol y volvé a habilitar el sitio.
6. Lo cargado entre el respaldo y la falla se vuelve a cargar a mano: el registro de cambios muestra hasta dónde llegaba la base.
