# Seguridad — Fase 0

Resumen de lo que cambió en el código y de lo que **tiene que hacer una persona** (el código no puede).

## Qué cambió

| Tema | Antes | Ahora |
|---|---|---|
| Avisos (toasts) | `innerHTML` y mensajes tomados de la URL (XSS) | `textContent`; los avisos viajan por sesión (`flash_set()`/`flash_get()`) y como atributo `data-toast` escapado |
| JavaScript con datos del servidor | `addslashes()` dentro de `<script>` | Atributos `data-*` con `e()`; `js()` solo si hace falta un objeto |
| Errores | `getMessage()` en pantalla | `error_log()` + mensaje genérico; sin `display_errors` salvo `APP_DEBUG=1` |
| Guarda del rol consulta | `PHP_SELF` (se salteaba con `cargar.php/historial.php`) | `SCRIPT_FILENAME` + `AcceptPathInfo Off` + `requiere_login()` / `requiere_rol()` |
| Sesión | cookie por defecto | cookie `imperio_sid` (`HttpOnly`, `SameSite=Lax`, `Secure` con HTTPS), modo estricto, ID nuevo al ingresar, vence a los 30 min sin actividad o a las 10 h |
| Usuario | rol leído una vez al ingresar | se revalida en cada pedido: un usuario eliminado o con otro rol se nota enseguida |
| Login | sin límite | 5 fallos por usuario o 20 por IP en 15 min bloquea; tiempo de respuesta parejo para usuarios inexistentes |
| Contraseñas | mínimo 4 | mínimo 10, máximo 72, distinta del usuario; las cuentas nuevas o reseteadas por un admin deben cambiarla al ingresar (`cambiar_password.php`) |
| Salir / Eliminar | enlaces GET (el token CSRF iba en la URL) | formularios POST con token CSRF |
| Carga de cobranzas | F5 o doble clic repetía el guardado | Post/Redirect/Get + token de un solo uso (`form_token()`) |
| Librerías | lucide y html2pdf desde CDN (el PDF de jornales estaba bloqueado por la CSP) | copias en `assets/vendor/` (lucide 1.84.0, html2pdf 0.10.1) |
| Servidor | CSP con `unsafe-eval` y dominios sin uso | CSP sin `unsafe-eval`, `object-src 'none'`, `form-action 'self'`, `frame-ancestors 'self'`; `Options -Indexes`; `.git`, `includes/`, `db/`, `docs/` bloqueados |
| Zona horaria | la del servidor | `America/Argentina/Buenos_Aires` en PHP y `-03:00` en la conexión MySQL |

## Cómo subirlo a producción

1. **Backup** de la base (phpMyAdmin → Exportar) y de los archivos.
2. **Migraciones**, en orden, desde `db/migraciones/` (ver `db/LEEME.md`): `000_schema_migraciones.sql` y `001_seguridad.sql`.
   Antes de la 001: `SELECT username, COUNT(*) FROM usuarios GROUP BY username HAVING COUNT(*) > 1;` tiene que dar 0 filas.
3. **Subir los archivos** (incluye `assets/vendor/`, `.htaccess`, `.user.ini`, `includes/auth.php` y `cambiar_password.php`). No hace falta subir `db/`, `docs/` ni `.env.example`.
4. En el `.env` de producción **no definas `APP_DEBUG`** (o dejalo en `0`).
5. **Probá**: ingresar, salir, cargar un cobro, ver el historial, abrir un recibo de jornales (el PDF se descarga) y entrar con un usuario "Solo liquidaciones".

El orden 2 → 3 o 3 → 2 es indistinto: sin la migración el sistema sigue andando y le avisa a los admins que falta aplicarla (las protecciones de login quedan desactivadas hasta entonces).

Consecuencias que van a notar:
- Todos tienen que **volver a ingresar** una vez (cambió el nombre de la cookie de sesión).
- Las cuentas que todavía tienen la clave guardada con MD5 van a tener que **elegir una contraseña nueva** al ingresar (la migración 001 las marca).

Si el hosting responde **error 500** en todo el sitio, es que no permite alguna directiva del `.htaccess`: borrá las líneas `Options -Indexes` y `AcceptPathInfo Off` (la guarda de roles también funciona sin ellas).

## Pendientes manuales

Estas tareas no se pueden hacer desde el código:

- Rotar las claves, llaves y contraseñas que alguna vez hayan estado expuestas (llaves SSH, contraseña de la base) y actualizar el `.env` de producción.
- Revisar en producción que no queden usuarios de ejemplo o heredados (`SELECT id, username, rol FROM usuarios;`).
- Revisar el historial de git en busca de archivos sensibles y limpiarlo si hace falta.
- Quitar la rama de contraseñas MD5 de `index.php` cuando `SELECT COUNT(*) FROM usuarios WHERE CHAR_LENGTH(password) = 32;` dé 0 en producción.
