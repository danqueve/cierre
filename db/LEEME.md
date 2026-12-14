# Migraciones de la base de datos

Cada archivo `NNN_nombre.sql` de `migraciones/` cambia el esquema y termina anotándose en la tabla
`schema_migraciones`. Cada una tiene su reversa `NNN_nombre.rollback.sql`.

## Cómo aplicarlas (local y producción)

1. Hacé un **backup** de la base (phpMyAdmin → Exportar).
2. Corré los archivos **en orden numérico**, de a uno, en phpMyAdmin (pestaña SQL → pegar → Continuar).
   Salteá los que ya figuren en `SELECT * FROM schema_migraciones;`.
3. Cada archivo explica arriba qué consulta previa tiene que dar 0 filas.
4. Si algo falla a la mitad, MySQL no deshace los `ALTER`: corré la reversa del archivo y revisá antes de reintentar.

## Si falta una migración

El sistema compara `ESQUEMA_REQUERIDO` (en `includes/db.php`) con la última migración aplicada
y le muestra un aviso a los administradores. Mientras falte, las funciones que dependen de ella
se desactivan en vez de romper el sistema.

## Controles de integridad

`verificaciones/integridad.sql` solo lee. Se corre después de restaurar un respaldo (prueba de restauración, ver
`docs/RESPALDOS.md`) y antes y después de subir migraciones: todas las filas de CONTROL tienen que dar 0.
Necesita la 008 aplicada: sobre una base sin ella da error.

Esta carpeta no hace falta subirla al hosting.
