# Seguridad

Qué protege el sistema, cómo está implementado y qué tiene que hacer una persona (el código no puede).

## Quién puede qué

La matriz está en un solo lugar: `PERMISOS` en `includes/auth.php`. Las pantallas, el menú y los botones preguntan con `puede('accion')` o `requiere_permiso('accion')`; ningún archivo compara roles a mano (una prueba lo verifica).

| Acción | Administrador | Supervisor | Solo liquidaciones |
|---|:-:|:-:|:-:|
| Ver el historial de cobranzas y la liquidación de cada cobrador | ✔ | ✔ | ✔ |
| Ver jornales (historial de horas y recibos) | ✔ | ✔ | |
| Cargar y editar cobranzas y jornales (semana abierta) | ✔ | ✔ | |
| Dashboard, reportes, exportaciones y hojas impresas | ✔ | ✔ | |
| Registrar la rendición de un cobrador | ✔ | ✔ | |
| Conciliar rendiciones o modificar una ya conciliada | ✔ | | |
| Anular y restaurar cierres | ✔ | | |
| Cerrar y reabrir semanas | ✔ | | |
| Catálogos (zonas, empleados y sus PIN) | ✔ | | |
| Ver Asistencia: quién fichó hoy y los fichajes de la semana | ✔ | ✔ | |
| Corregir marcas, liquidar desde los fichajes, horario y tablets | ✔ | | |
| Usuarios (altas, roles, contraseñas, bajas) | ✔ | | |
| Registro de cambios y revisión de datos | ✔ | | |

Cómo se aplica:

1. **Guarda central** (`aplicar_guarda_rol()`, corre en cada pedido desde `includes/db.php`): cada pantalla tiene su permiso en `PERMISO_PAGINA`. **Una pantalla que no figura se niega a todos**, así que una página nueva no queda abierta por olvido; una prueba falla si falta declararla. La excepción son `api/` y `kiosco/`, que usa la tablet (ver *Asistencia: la tablet y los PIN*).
2. **Cada pantalla** vuelve a exigir su permiso al empezar (`requiere_permiso()`), y una prueba verifica que coincida con la matriz.
3. El rol se **revalida contra la base en cada pedido**: un usuario eliminado o con otro rol se nota enseguida.
4. Quien no tiene permiso vuelve a su pantalla de inicio con el aviso "No tenés permiso para abrir esa pantalla".
5. La separación de funciones se mantiene en el código de negocio: solo un administrador concilia, y un supervisor no puede modificar una rendición ya conciliada.

## Sesión, ingreso y contraseñas

| Tema | Cómo está |
|---|---|
| Cookie de sesión | `imperio_sid`: `HttpOnly`, `SameSite=Lax`, `Secure` con HTTPS, modo estricto, limitada a la carpeta del sitio |
| Vencimiento | 30 minutos sin actividad o 10 horas desde el ingreso |
| Al ingresar o cambiar la contraseña | ID de sesión nuevo y token CSRF nuevo |
| Límite de intentos | 5 fallos por usuario o 20 por IP en 15 minutos bloquea el ingreso; el tiempo de respuesta es parejo para usuarios que no existen |
| Contraseñas | Mínimo 10 y máximo 72 caracteres, distinta del usuario, guardadas con bcrypt. Las cuentas nuevas o reseteadas por un administrador deben elegir una propia al ingresar |
| Hashes MD5 heredados | **Ya no se aceptan.** Esas cuentas no pueden ingresar hasta que un administrador les asigne una contraseña nueva (Usuarios → Contraseña); la lista de usuarios las marca |
| CSRF | Token en todos los formularios que cambian datos; salir y anular/eliminar son POST. La API de la tablet no usa cookies (se identifica con su cabecera), así que no lleva token |
| Doble envío | Token de un solo uso en la carga (`form_token()`) |

## Registro de eventos de seguridad

Se guardan en la tabla `auditoria` (pantalla *Registro de cambios*, solo administradores), dentro de la misma transacción que el cambio: si no se puede registrar, el cambio no se hace (salvo los eventos de ingreso, más abajo).

| Acción | Cuándo | Qué se guarda |
|---|---|---|
| `login_ok` | Ingreso correcto | Quién, desde qué IP y cuándo |
| `login_bloqueo` | El intento que supera el límite (una vez por bloqueo, no por cada intento siguiente) | El usuario que se intentó y la IP; no se hace pasar por un usuario real |
| `crear_usuario` | Alta | Usuario y rol |
| `cambiar_rol` | Cambio de rol | Rol anterior y nuevo |
| `resetear_password` | Un administrador asigna una contraseña a otra persona | Quién y a quién |
| `cambiar_password` | Alguien cambia la suya | Quién |
| `eliminar_usuario` | Baja | Usuario y rol que tenía |
| `agregar_marca`, `anular_marca` | Se corrige un fichaje | La marca y el motivo |
| `crear_tablet`, `baja_tablet` | Alta y baja de una tablet | El nombre; nunca la clave |
| `editar_horario`, `editar_carga_manual` | Cambios en los ajustes de asistencia | El valor anterior y el nuevo |
| Cambios de PIN (en los datos del empleado) | Catálogos | Solo si tiene PIN; nunca el PIN ni su hash |

**Nunca** se guardan contraseñas ni hashes. Los fallos de ingreso uno por uno no van a la auditoría (se evita llenarla ante un ataque): quedan en `login_intentos` durante 30 días. Los eventos de ingreso (`login_ok` y `login_bloqueo`) son la excepción: si por algún motivo no se pueden registrar, se avisa en el log del servidor y el ingreso sigue (la auditoría no debe impedir que la gente entre a trabajar).

## Política de contenido y encabezados

Los define `.htaccess` (necesita `mod_headers`; si el hosting no lo tiene, los encabezados no se aplican y conviene pedirlo):

| Encabezado | Valor |
|---|---|
| `Content-Security-Policy` | `default-src 'self'`; `script-src 'self'` (**sin** `unsafe-inline` ni `unsafe-eval`); estilos propios y Google Fonts; `object-src 'none'`; `form-action 'self'`; `frame-ancestors 'none'` |
| `X-Frame-Options` | `DENY` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | cámara, micrófono, geolocalización, pagos y USB desactivados |
| `Cross-Origin-Opener-Policy` | `same-origin` |
| `Strict-Transport-Security` | la envía la aplicación (`enviar_hsts()`), **solo si la conexión ya es HTTPS** (también detrás de un proxy con `X-Forwarded-Proto`); seis meses, sin `includeSubDomains` ni `preload` |

**Cómo se programa con esta política:** ningún `<script>` ni atributo `onclick`/`oninput` en línea (el navegador los bloquea). El JavaScript va en `assets/js/*.js`; los datos del servidor viajan en atributos `data-*` (siempre con `e()`) o en un bloque `<script type="application/json">`, que no se ejecuta. Los estilos en línea (`style=""`) sí están permitidos.

Se comprobó con Chrome real, recorriendo todas las pantallas con los tres roles en escritorio y celular, que no hay violaciones de la política, y con un control negativo: un script y un `onclick` en línea quedan bloqueados.

## Otras protecciones

| Tema | Cómo está |
|---|---|
| XSS | `e()` en toda salida; avisos con `textContent`; `js()` (`json_encode` con `JSON_HEX_*`) si hace falta un objeto en JavaScript |
| Errores | `error_log()` y mensaje genérico; sin `display_errors` salvo `APP_DEBUG=1` en un `.env` de desarrollo |
| Servidor | `Options -Indexes`, `AcceptPathInfo Off`; `.git`, `includes/`, `db/`, `docs/`, `scripts/`, `tests/`, `vendor/`, los archivos `.env`, `.sql`, `.md`, `.log` y los de `api/` que empiezan con `_` no se sirven por web; por `http` redirige a `https` (salvo en desarrollo local; necesita `mod_rewrite`) |
| Librerías | Copias locales en `assets/vendor/` (lucide, html2pdf): no se cargan scripts de terceros |
| Zona horaria | `America/Argentina/Buenos_Aires` en PHP y `-03:00` en la conexión a MySQL |
| Respaldos | Ver `docs/RESPALDOS.md` |

## Asistencia: la tablet y los PIN

La tablet ficha sin iniciar sesión en Cierres, así que `api/` y `kiosco/` quedan fuera de la guarda de roles: `kiosco/` es una pantalla sin datos propios y `api/` solo responde a una tablet dada de alta.

| Tema | Cómo está |
|---|---|
| Identidad de la tablet | Clave al azar de 48 caracteres hexadecimales en la cabecera `X-Device-Token`. En la base queda solo su SHA-256. Se muestra una vez y se da de baja en *Asistencia → Ajustes* |
| Enlace de activación | La clave va después de `#`, que el navegador no envía: no queda en los registros del servidor |
| PIN | 5 dígitos, distinto para cada persona; se rechazan los de dígitos iguales, escaleras y alternados. Se guarda el SHA-256 de `sal:PIN`, con la sal en `.env` (`ASIS_PIN_SALT`). No se puede volver a ver |
| Cada marca | El servidor vuelve a comprobar el PIN contra ese empleado, que esté activo y que no sea domingo. Rechaza las de más de 31 días; una hora adelantada se toma como "ahora"; un reintento no duplica; dos toques en menos de 2 minutos cuentan como uno; el cuerpo no puede pasar de 4 KB |
| Errores | La API responde sin detalles y deja el motivo en el log del servidor |
| Cámara y fotos | No se usan |

Los toques en la tablet no van a la auditoría: cada marca queda guardada con la tablet que la mandó y cuándo llegó, y no se borra (se anula con motivo).

### Límites que conviene conocer

- **Quien tenga la tablet o su clave puede averiguar los PIN.** Para fichar sin internet, la tablet recibe la sal y el hash de cada PIN, y con 5 dígitos hay solo 100.000 combinaciones. Con la clave además se puede enviar una marca por cualquier empleado con PIN. El PIN no sirve para ingresar a Cierres.
- **La hora de la marca la pone la tablet.** Se corrige con el reloj del servidor mientras hay conexión; sin conexión, quien pueda cambiar la hora del aparato puede mover la marca. Con la clave se pueden enviar marcas de hasta 31 días atrás. *Fichajes* señala las marcas que tardaron más de 5 minutos en llegar, así que una hora atrasada a mano queda a la vista. Una adelantada solo se ve si la marca llega más de 5 minutos después de la hora falsa. Por eso la pantalla de la tablet tiene que estar fijada.
- **No hay foto:** nada impide fichar con el PIN de otra persona. Conviene que la tablet esté a la vista.
- El freno después de 5 PIN equivocados es de la pantalla, no del servidor.
- **Las marcas sin enviar viven solo en el navegador de la tablet.** Si se borran sus datos antes de que se envíen, se pierden.

### Si se pierde o roban la tablet

1. *Asistencia → Ajustes* → **Dar de baja**. Su clave deja de servir en el momento.
2. Cambiar los PIN en *Catálogos*.
3. Revisar *Fichajes* desde el último día seguro y anular lo que no corresponda.
4. Activar otra tablet.

Si se filtra el `.env`, además de cambiar la contraseña de la base hay que cambiar `ASIS_PIN_SALT` y volver a cargar todos los PIN.

## Cómo subirlo a producción

1. **Respaldo** de la base (ver `docs/RESPALDOS.md`) y de los archivos.
2. **Antes de subir, revisá las cuentas con hash MD5**:
   ```sql
   SELECT username, rol FROM usuarios WHERE password NOT LIKE '$%';
   ```
   Esas cuentas dejan de poder ingresar. **Asegurate de que al menos un administrador tenga una contraseña moderna** y pueda ingresar: es quien resetea al resto. Si ninguno la tiene, generá un hash y cargalo a mano (después elige su contraseña al ingresar):
   ```
   php -r "echo password_hash('UnaClaveTemporalLarga-123', PASSWORD_DEFAULT), PHP_EOL;"
   ```
   ```sql
   UPDATE usuarios SET password = '<el hash generado>', debe_cambiar_password = 1 WHERE username = '<administrador>';
   ```
3. Las migraciones de la base se corren como indica `docs/DESPLIEGUE.md`. Los eventos de seguridad usan la tabla `auditoria` (migración 002); la asistencia trae la suya (008) y sus pasos propios, en la misma guía.
4. **Subir los archivos**, incluidas las carpetas `assets/js/`, `api/` y `kiosco/` completas y los `.htaccess`. `scripts/` solo si el respaldo se programa en ese servidor. No hace falta subir `db/`, `docs/`, `tests/`, `tablet-android/`, `vendor/` ni `.env.example`.
5. En el `.env` de producción **no definas `APP_DEBUG`** (o dejalo en `0`).
6. **Verificá los encabezados**: `curl -sI https://tu-sitio/index.php` tiene que mostrar `Content-Security-Policy` con `script-src 'self'`, `X-Frame-Options: DENY` y, por HTTPS, `Strict-Transport-Security`. Y `curl -sI http://tu-sitio/index.php` tiene que responder `301` hacia `https`.
7. **Probá por rol** (administrador, supervisor, solo liquidaciones): ingresar, cargar un cobro, abrir un recibo de jornales (el PDF se descarga), cambiar de mes en el historial y entrar a una pantalla que no corresponde (tiene que volver al inicio con el aviso). Con la consola del navegador abierta no debería aparecer ningún error de política de contenido.

Si el hosting responde **error 500** en todo el sitio, es que no permite alguna directiva del `.htaccess`: borrá las líneas `Options -Indexes` y `AcceptPathInfo Off` (la guarda de roles también funciona sin ellas).

## Pendientes manuales

Estas tareas no se pueden hacer desde el código:

- Rotar las claves, llaves y contraseñas que alguna vez hayan estado expuestas (llaves SSH, contraseña de la base) y actualizar el `.env` de producción.
- Revisar en producción que no queden usuarios de ejemplo o heredados (`SELECT id, username, rol FROM usuarios;`).
- Revisar el historial de git en busca de archivos sensibles y limpiarlo si hace falta.
- Programar los respaldos y hacer la primera prueba de restauración (`docs/RESPALDOS.md`).
- Confirmar que el sitio se sirve por HTTPS (para que rijan la cookie `Secure` y HSTS).
