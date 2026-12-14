# Plan: incorporar Asistencia (fichaje con tablet) a Cierres

Versión 2 · 2026-12-14, con las respuestas del usuario. Fuente revisada: repo `danqueve/asistencia` (commit `1e261d9`)
y Cierres en `e47ff12`.

## Objetivo

Que las horas de los jornales no se tipeen más. Cada empleado ficha entrada y salida en una tablet con su PIN.
Antes de liquidar, el admin encuentra los horarios de la semana ya cargados, completa lo que falte (por ejemplo, una
salida que alguien no fichó), pone el valor hora y liquida. Al liquidar, los horarios de ese empleado y esa semana
quedan cerrados.

## Reglas acordadas

| Tema | Decisión |
|---|---|
| Jornada | Una sola por día: **entrada y salida**. Sin almuerzo fichado |
| Días | Lunes a sábado. El domingo no se ficha |
| Medianoche | Ninguna jornada pasa de las 00:00 |
| Horas que se pagan | **Todo lo fichado**: de la entrada a la salida, también antes o después del horario |
| Horario | Uno igual para todos, de lunes a sábado (se carga en Ajustes: entrada, salida y tolerancia) |
| Tolerancia | Solo para la entrada: dentro de la tolerancia cuenta desde la hora de entrada; después, desde la hora real y queda marcada la tardanza |
| PIN | **5 dígitos**, único por empleado |
| Foto y cámara | **No se usan** |
| Valor hora | Se pone **al liquidar** (sugerido el del catálogo, editable) |
| Correcciones | **Solo el admin** carga o anula marcas, siempre con motivo |
| Liquidar | **Solo el admin**, **empleado por empleado**. Al liquidar se cierran los horarios de ese empleado en esa semana |
| Tablas viejas | `categorias` y `flyers` son de un sistema viejo que ya no se usa: no hay riesgo de choque de nombres |

## Enfoque

Asistencia **no se instala como sistema aparte**: se incorpora como módulo de Cierres (mismo repo, misma base, mismo
login y roles). De Asistencia se toman la pantalla de la tablet, la API y las reglas de cálculo. Se descartan su login,
sus usuarios, su auditoría, su tabla de liquidaciones, la cámara y las fotos.

Liquidar a un empleado crea su liquidación de jornal normal de Cierres (`cierres_semanales` tipo `jornal` +
`detalles_diarios`), así que recibo, reportes, dashboard, cierre de semana, auditoría y respaldo siguen igual.
Como la jornada es una sola entrada y una sola salida, entra exacta en el modelo actual de un par por día: **no hace
falta tocar ningún cálculo de horas existente**.

## Qué se toma, qué se adapta y qué se descarta

| Asistencia | En Cierres |
|---|---|
| `admin/login.php`, `logout.php`, tabla `usuarios`, `herramientas/crear_admin.php` | Se descarta. Login, roles y `PERMISOS` de Cierres |
| `inc/auth.php` (sesión, CSRF, flash) | Se descarta. `includes/auth.php` y `includes/db.php` |
| `inc/bootstrap.php` + `config.php` | Se adapta. Conexión desde `.env`; `ASIS_PIN_SALT` nuevo en `.env` y `.env.example` |
| tabla `empleados` (PIN, valor hora) | Se fusiona con `empleados` de Cierres: columna `pin_hash`; el PIN se carga en Catálogos |
| tablas `marcas`, `dispositivos`, `config` | Se crean como `asis_marcas`, `asis_dispositivos`, `asis_config` (el prefijo agrupa el módulo) |
| tablas `liquidaciones`, `liquidacion_items` | Se descartan. La liquidación es el cierre tipo `jornal` |
| tabla `auditoria` y `auditar()` propios | Se descartan. `auditar()` de Cierres (antes/después) |
| `inc/calculo.php` | Se adapta a la regla entrada/salida como funciones puras en `includes/asistencia.php`, con pruebas |
| `kiosco/` | Se mantiene, sin cámara y con PIN de 5 dígitos |
| `api/estado.php`, `api/fichar.php` | Se mantienen, sin fotos y verificando el PIN en el servidor |
| `admin/index.php` (Hoy) | `asistencia.php` |
| `admin/fichajes.php` | `fichajes.php` |
| `admin/liquidacion.php` | Modo "desde fichajes" de `cargar_horas.php` (ya es el formulario de liquidación de jornales) |
| `admin/recibo.php` | `liquidar_horas.php` existente, sin cambios |
| `admin/exportar.php` | `exportar.php` existente, con un tipo nuevo (fichajes) |
| `admin/ajustes.php` | `asistencia_ajustes.php` (horario, tolerancia y tablets), solo admin |
| `admin/foto.php`, `storage/` | Se descartan (sin fotos) |

## Reglas de cálculo de un día

1. **Entrada** = primera marca del día. **Salida** = última marca del día.
2. Las marcas del medio (un toque de más) no cuentan; se muestran como "marca de más" para que el admin las vea.
3. Una sola marca → **"falta la salida"**: ese día no suma hasta que el admin cargue la salida a mano.
4. Tolerancia en la entrada (regla de arriba). Lo que se guarda en la liquidación es la hora computable (por ejemplo,
   08:00 si llegó 08:04); la hora real queda en `asis_marcas` y se ve en Fichajes.
5. Avisos para revisar antes de liquidar: falta la salida, jornada de menos de 1 hora (probable toque de más a la
   mañana), jornada de más de `MAX_MINUTOS_TURNO` (20 h), tardanza.
6. Se paga al minuto, como hoy (`minutos / 60 × valor hora`).

## Cómo queda el trabajo de cada semana

1. **De lunes a sábado**: cada empleado ficha en la tablet. La tablet muestra **ENTRADA** con el primer toque del día y
   **SALIDA** con los siguientes (vale la última). Dos toques seguidos en menos de 2 minutos se ignoran.
   Admin y supervisor ven **Asistencia → Hoy**: quién entró, quién salió, quién no fichó, tardanzas y si la tablet
   lleva más de 5 minutos sin conectarse.
2. **Al liquidar** (desde el sábado de esa semana): **Asistencia → Fichajes** muestra cada empleado con sus días ya
   cargados y los avisos. El admin corrige lo que falte (agregar o anular marcas, con motivo y auditado).
3. El admin toca **Liquidar** en un empleado. Se abre el formulario de jornales (`cargar_horas.php`) con los horarios de
   la semana precargados y de solo lectura ("se corrigen en Fichajes"). El admin pone el valor hora (sugerido el del
   catálogo), los ingresos extra y los descuentos, y guarda.
4. Se crea la liquidación (`origen = 'fichaje'`) y **los horarios de ese empleado en esa semana quedan cerrados**: no se
   pueden agregar ni anular marcas. El recibo es el de siempre (`liquidar_horas.php`).
5. **Para corregir una liquidación ya hecha**, el admin la reabre: se anula con motivo (lo que ya hace
   `anular_cierre.php`), las marcas se pueden corregir otra vez y se vuelve a liquidar.
6. **Cerrar la semana de Cierres** como hoy. La lista de control suma un bloqueo: no se puede cerrar si hay empleados con
   fichajes en esa semana todavía sin liquidar (después ya no se podrían liquidar).

Quien fichó esa semana no se liquida a mano **una vez terminada la prueba en paralelo**: se destilda "Permitir cargar
a mano" en Asistencia → Ajustes (arranca tildado, para poder comparar). Con cualquiera de las dos opciones no se puede
pagar dos veces la misma semana. Los que no fichen siguen con la carga manual de siempre.

## Choques detectados y cómo se resuelven

1. **Par entrada/salida por día**: resuelto por la regla de una sola jornada. El modelo actual alcanza.
2. **Más de dos marcas**: vale la primera y la última; las del medio se muestran como "de más".
3. **Domingo**: la tablet no deja fichar ("Hoy no se ficha") y la API rechaza la marca.
4. **Medianoche**: no hay jornadas que la crucen; `cruza_medianoche` queda en 0 para las liquidaciones por fichaje.
5. **Nombres de tablas**: sin riesgo; se usa el prefijo `asis_` para agrupar el módulo.
6. **Nombres de archivos**: las pantallas nuevas usan nombres que no existen en la raíz (`asistencia.php`,
   `fichajes.php`, `asistencia_ajustes.php`); `index.php`, `exportar.php`, `login.php` y `foto.php` de Asistencia no se
   traen. Las pantallas de Asistencia tienen JS en línea (`onchange`, `onsubmit`, `onclick`) que la CSP de Cierres
   bloquea → se pasan a `assets/js/*.js` con atributos `data-*`, como el resto del sistema.
7. **Cámara**: no se usa. Se quita del kiosco y la CSP y `Permissions-Policy: camera=()` de Cierres quedan como están.
8. **Sesión en la API**: `includes/db.php` inicia sesión y aplica la guarda de roles. Se separa la conexión en
   `includes/conexion.php` (la usan `db.php` y `api/`). La API no abre sesión: se autentica solo con el token de la
   tablet, que se guarda hasheado y se da de baja desde Ajustes.
9. **Valor hora**: se pone al liquidar. Como el chequeo de la base exige `valor_hora > 0` en los jornales, la
   liquidación recién se crea cuando el admin lo completa; hasta entonces los horarios viven en `asis_marcas` y se ven
   precargados. La salida olvidada la carga el admin a mano en Fichajes.
10. **Tablas MyISAM en el WAMP local**: la 008 declara `ENGINE=InnoDB` y `DEFAULT CHARSET=utf8mb4` en cada tabla, y
    `db/verificaciones/migraciones.sql` controla el motor de las tablas nuevas.
11. **Cierre de horarios**: se cierran al liquidar, por empleado y semana (la liquidación vigente es el candado). Las
    marcas que lleguen después (por ejemplo, la tablet estuvo sin internet) se guardan igual, porque la tablet no debe
    perderlas, y Fichajes las muestra como "llegó después de liquidar" para que el admin decida si reabre.
12. **PIN de 5 dígitos**: el teclado del kiosco pide 5; Catálogos rechaza los obvios (00000, 12345, 11111…) y los
    repetidos. La tablet manda el hash del PIN y el servidor lo compara (hoy el servidor acepta cualquier empleado).
13. **Fotos**: no hay. Sin carpeta `storage/`, sin `foto.php`, sin respaldo de archivos.

## Modelo de datos: migración `008_asistencia.sql` (+ reversa)

- `asis_dispositivos`: id, nombre, token_hash UNIQUE, activo, ultimo_contacto, creado_por, creado_en.
- `asis_marcas`: id, uuid UNIQUE, empleado_id (FK `empleados`), momento, origen (`kiosco`/`manual`),
  dispositivo_id (FK), recibido_en, demora_seg, anulada, motivo, usuario_id; índices (empleado_id, momento) y (momento).
- `asis_config` (clave, valor): hora_entrada, hora_salida, tolerancia_min.
- `empleados` + `pin_hash CHAR(64) NULL UNIQUE`.
- `cierres_semanales` + `origen ENUM('manual','fichaje') NOT NULL DEFAULT 'manual'` y `liquidado_en DATETIME NULL`
  (para señalar marcas que llegaron después).
- `ESQUEMA_REQUERIDO = 8`; controles nuevos en `db/verificaciones/integridad.sql` (por ejemplo: marcas en domingo,
  liquidaciones por fichaje con días sin salida) y en `migraciones.sql`.

## Permisos nuevos (`includes/auth.php`)

| Acción | Roles | Para qué |
|---|---|---|
| `asistencia.ver` | admin, supervisor | Hoy y Fichajes (solo lectura) |
| `asistencia.gestionar` | admin | Agregar y anular marcas, liquidar desde fichajes, reabrir, horario, tablets |

El PIN se carga en Catálogos, que ya es solo de admin. El rol consulta no ve Asistencia. En el menú entra **una sola**
opción "Asistencia" (con pestañas Hoy / Fichajes), porque el del admin ya salta de línea. `PermisosTest` obliga a
declarar cada pantalla nueva en `PERMISO_PAGINA`.

## Fases

### Fase 1 · Base y cálculo (sin pantallas) — HECHA (2026-12-14)
- Migración `008_asistencia.sql` y su reversa. Ensayada en MySQL 8.4 y MariaDB 11.4: aplicar, controlar, revertir
  (el esquema queda idéntico) y volver a aplicar. En la Fase 5 se repitió sobre copias utf8mb3; falta MySQL 8.0 (no hay uno local).
- `includes/conexion.php` separado de `includes/db.php` (`conexion_abrir()`), con el mismo orden de siempre: primero la
  sesión, después la conexión. Probado el camino de fallo (aviso genérico, sin datos internos).
- `includes/asistencia.php` (puro) e `includes/asistencia_bd.php` (base): jornada, semana, paso a `detalles_diarios`,
  PIN, horario, marcas cargadas a mano y anuladas con auditoría.
- Controles nuevos en `db/verificaciones/migraciones.sql` (14 objetos de la 008) e `integridad.sql` (4 controles).
- 86 pruebas nuevas (70 unitarias y 16 de base). Suite completa: 413 pruebas, todas pasan en MySQL 8.4 y en
  MariaDB 11.4. También se verificó que las pruebas fallen si se rompe a propósito la tolerancia, el candado, el filtro
  de marcas anuladas o la auditoría.

Decisiones de detalle que se tomaron al implementar (no cambian lo acordado):
- Dos marcas a **menos de 2 minutos** son el mismo toque: sin eso, un doble toque daría una jornada de 0 horas y
  taparía la salida olvidada. Con 2 minutos justos ya son dos marcas.
- **Bloquean la liquidación** (`a_revisar`): falta la salida, jornada de más de 20 horas y marcas en domingo.
  **Solo se avisan**: jornada de menos de 1 hora, marcas de más y tardanza.
- El candado de las marcas lo pone la liquidación **por fichaje** (`origen = 'fichaje'`), no una cargada a mano:
  así durante el piloto se puede seguir corrigiendo marcas aunque ya exista la liquidación manual de esa semana.
- Todo se calcula al **minuto** (08:05:59 es 08:05), igual que el sistema original.
- Las reglas de integridad viven también en la base: una marca de la tablet siempre trae su dispositivo, una marca a
  mano siempre trae usuario y motivo, una anulación siempre trae quién, cuándo y por qué, y solo un jornal con fecha de
  liquidación puede tener origen `fichaje`.
- Los **permisos** (`asistencia.ver` y `asistencia.gestionar`) se agregan en la Fase 3 junto con las pantallas:
  `PermisosTest` no deja declarar una acción que ninguna pantalla use.
- Subir este código antes de aplicar la 008 es inofensivo: solo hace que el administrador vea el aviso de migración
  pendiente (ahora `ESQUEMA_REQUERIDO = 8`); ninguna pantalla actual usa las tablas nuevas.
- Las pruebas de base aceptan `CIERRES_TEST_DB` y `CIERRES_TEST_PORT` para correr contra una copia descartable sin
  tocar la base del `.env` (la base local tiene tablas MyISAM y sin la 005, y ahí esas pruebas se saltean solas).

### Fase 2 · API y tablet — HECHA (2026-12-14)
- `api/estado.php` y `api/fichar.php` (con `api/_inicio.php`, `api/.htaccess` que bloquea los archivos que empiezan
  con `_`) sobre `includes/conexion.php`: no abren sesión, solo se autentican con el token de la tablet.
- `includes/asistencia_kiosco.php`: alta, autenticación y baja de tablets, estado que baja la tablet y recepción de
  marcas. Las reglas de la marca son una función pura (`asis_validar_entrada_tablet`) y el resto usa la base.
- `kiosco/` (`index.php`, `app.js`, `sha256.js`, `kiosco.css`, `sw.js`, `manifest.json`, `icono.svg`): sin cámara,
  PIN de 5, ENTRADA / SALIDA, aviso de domingo, cola sin internet, tipografías del sistema.
- 62 pruebas nuevas (40 unitarias y 22 de base). Suite completa: 475 pruebas, todas pasan en MySQL 8.4 y MariaDB 11.4;
  las unitarias también en PHP 8.0 y 8.4. Se rompieron a propósito 13 reglas (PIN, doble toque, baja de tablet,
  empleados y marcas que ve la tablet, demora, futuro, hash del token, sal) y las pruebas fallaron en cada caso.
- **No hizo falta una migración 009**: la 008 ya tiene todo.

Cómo habla la tablet con el servidor:
- `GET api/estado.php` (cada minuto): hora del servidor, sal del PIN, horario, empleados activos **con PIN** (con el
  hash) y las marcas de hoy de cada uno. Con eso la tablet ficha sin internet.
- `POST api/fichar.php` con `{uuid, empleado_id, momento_ms, pin_hash}`. El servidor vuelve a verificar el hash contra el
  del empleado (`hash_equals`): no acepta marcas de empleados sin PIN, inactivos o con el PIN cambiado. Respuestas:
  200 (guardada, o `repetida`), 401 (token inválido o tablet dada de baja), 405, 413 (cuerpo de más de 4 KB), 422
  (`pin_incorrecto`, `empleado_inactivo`, `empleado_inexistente`, `domingo`, `marca_muy_vieja`, `datos_invalidos`),
  500 (error interno, sin detalles; la tablet lo toma como "sin conexión" y reintenta).

Decisiones de detalle de esta fase:
- **Marca adelantada** (reloj de la tablet corrido): se toma como "ahora". El original dejaba pasar hasta 60 segundos a
  futuro y una marca de las 23:59 del sábado podía quedar como domingo.
- **Marca vieja**: se acepta hasta 31 días (el original, 14). Más que eso significa que el reloj está roto.
- **Marca que llega tarde** (la tablet estuvo sin internet) se guarda igual aunque la semana ya esté liquidada o
  cerrada; `demora_seg` y `recibido_en` quedan para que Fichajes la señale en la Fase 3.
- **Doble toque**: a menos de 2 minutos de otra marca vigente del mismo empleado se ignora (`repetida`); a 120 segundos
  justos es otra marca. Una marca anulada no cuenta.
- **Marca rechazada por el servidor** (por ejemplo, le cambiaron el PIN mientras la tablet estaba sin internet): la
  tablet la saca de la cola, para no trabarla, y **muestra un aviso durante 48 horas** con nombre, día, hora y motivo,
  para que alguien la cargue a mano. Es la única forma de que no se pierda en silencio.
- **PIN equivocado**: a los 5 seguidos el teclado se frena 30 segundos.
- **Activación**: el enlace lleva el token después de `#` (`kiosco/#activar=…`), no en `?activar=`. El navegador no manda
  el fragmento al servidor, así el token no queda en los registros de Apache. **La Fase 3 tiene que mostrar el enlace
  con ese formato.**
- **Sin Google Fonts**: tipografías del sistema; la tablet abre igual sin internet y no consulta a un tercero.
- **SHA-256 propio de respaldo** (`kiosco/sha256.js`): `crypto.subtle` solo existe con https o `localhost`; por
  `http://` (una prueba por la red local) se usa este, verificado contra el de Node en 319 textos.
- **Token**: 48 hexadecimales; en la base queda solo su SHA-256.
- `kiosco/index.php` es PHP solo para versionar el CSS y el JavaScript por fecha de archivo (`asset()`): una tablet no
  se queda con un `app.js` viejo.
- En vertical (celular) el teclado ocupa el alto que sobra: con el aviso de marcas rechazadas la última fila quedaba
  fuera de la pantalla.

Cómo se probó de punta a punta (copia descartable de la base, servidor PHP propio, `.env` propio; no se tocó la base
local ni su `.env`): la API por HTTP (401, 405, 413, JSON roto, PIN equivocado, marca correcta, reintento, doble toque,
domingo) y la pantalla en el navegador (PIN equivocado, ENTRADA, "YA FICHASTE", SALIDA, fichar **sin internet** y que
la cola sincronice sola con su demora, marca rechazada con aviso, domingo, freno por 5 PIN, vista de celular), con la
CSP real del `.htaccess` y sin violaciones.

**No se pudo probar** (queda para la Fase 5, con la tablet real):
- El **service worker** en un navegador: el panel integrado de la app no puede registrar ninguno (ni uno vacío). Se
  probó en la Fase 5 con Chrome sin ventana y apareció un fallo, ya corregido (ver la Fase 5).
- Una petición con la clave de una tablet bajo Apache (en la Fase 5 se comprobaron las respuestas sin clave).
- Una tablet o un celular reales y por https.
- Antes de usar la API hay que agregar `ASIS_PIN_SALT` al `.env` de cada entorno; sin eso `estado.php` responde 500.

### Fase 3 · Pantallas dentro de Cierres — HECHA (2026-12-14)
- `asistencia.php` (Hoy): quién está trabajando, quién salió, quién no fichó, tardanzas y aviso si la tablet lleva más
  de 5 minutos sin conectarse. No se refresca sola (mantendría la sesión abierta para siempre): tiene "Actualizar".
- `fichajes.php`: resumen de la semana y, por empleado, cada día con sus marcas reales, las horas que se liquidan y los
  avisos. El admin agrega marcas (con "Cargar salida" en el día que falta) y las anula, siempre con motivo. El
  supervisor solo mira.
- `asistencia_ajustes.php` (solo admin): horario y tolerancia (queda auditado), alta y baja de tablets, y el enlace de
  activación, que se muestra una sola vez y no se guarda en ningún lado.
- PIN en `catalogos.php`: se carga, se reemplaza o se quita; nunca se muestra. La auditoría solo anota si hay PIN,
  no guarda el hash.
- Permisos `asistencia.ver` (admin y supervisor) y `asistencia.gestionar` (admin), y "Asistencia" en el menú.
- `assets/js/asistencia.js` (copiar el enlace) y estilos en `imperio.css`; en el celular los días se apilan.
- Corrección en la tablet (Fase 2): si el enlace de activación se pegaba con la pantalla ya abierta, no activaba.
- 37 pruebas nuevas; suite completa: 512 pruebas, todas pasan en MySQL 8.4 y MariaDB 11.4; las unitarias también en
  PHP 8.0 y 8.4.
  Se rompieron a propósito 11 reglas y las pruebas fallaron en cada caso.
- Probado en el navegador con una copia descartable: cargar PIN (repetido y obvio se rechazan), crear la tablet,
  activarla, fichar con ese PIN, verlo en Hoy, agregar y anular marcas, cambiar el horario, dar de baja la tablet,
  permisos del supervisor, vista de celular y la CSP real sin errores.

### Fase 4 · Liquidación desde fichajes — HECHA (2026-12-14)
- Botón **Liquidar** en `fichajes.php` (solo admin, desde el sábado, sin días por corregir). Abre `cargar_horas.php` con
  los horarios de solo lectura y los avisos de cada día; se ponen valor hora, extras y descuentos, y va al recibo.
- El servidor **vuelve a calcular las horas desde las marcas** (no confía en el formulario) y rechaza la liquidación si
  las marcas cambiaron mientras estaba abierto (huella de los horarios).
- En una liquidación por fichaje, "Editar importes" cambia solo el dinero. Para cambiar horarios: anular, corregir las
  marcas y volver a liquidar. Solo el admin.
- Fichajes muestra en las semanas liquidadas las horas que se pagaron, aunque después cambie el horario o la tolerancia.
- El cierre de semana se bloquea si alguien fichó y no tiene liquidación (`semanas.php` dice quién).
- Restaurar una liquidación anulada avisa si las marcas cambiaron después de anularla.
- "Exportar CSV" de los fichajes de la semana y un control nuevo en `db/verificaciones/integridad.sql`.
- Interruptor "Permitir cargar a mano las horas de quienes fichan" en Ajustes, para la prueba en paralelo.
- Corrección en la Fase 1: al agregar o anular una marca, el candado ahora lee la liquidación con bloqueo (dos acciones
  al mismo tiempo podían saltearlo).
- 21 pruebas nuevas, entre ellas la de caracterización (mismos días guardados y mismas cifras del reporte mensual que
  una carga a mano). Suite completa: 533 pruebas, todas pasan en MySQL 8.4 y MariaDB 11.4; las unitarias también en PHP
  8.0 y 8.4. Se rompieron a propósito 13 reglas y las pruebas fallaron en cada caso.
- Probado en el navegador con una copia descartable y datos inventados: liquidar, recibo, editar importes, semana
  liquidada, CSV, aviso y bloqueo de la carga a mano, cierre de semana, restaurar, permisos del supervisor, vista de
  celular y consola sin errores con la CSP real.

### Fase 5 · Piloto y despliegue — EN CURSO
Hecho (2026-12-14): la guía de despliegue y las notas de seguridad, con el despliegue ensayado en copias. Falta lo que
necesita el sitio real: aplicar la 008, la tablet, los PIN y las dos semanas en paralelo.

Corrección de la Fase 2 encontrada al ensayar: la tablet no guardaba el CSS ni el JavaScript hasta la segunda carga, así
que recién activada no arrancaba sin internet. Ahora `kiosco/sw.js` los guarda al instalarse.

Agregado: *Fichajes* y su CSV señalan las marcas que tardaron más de 5 minutos en llegar (`ASIS_DEMORA_AVISO_SEG`), que
es como se nota una tablet sin internet o con la hora atrasada a mano.

- **Dos semanas en paralelo**: se ficha en la tablet y se sigue cargando a mano; se comparan horas por empleado antes de
  dejar la carga manual. Mientras dure, la liquidación de cada semana se hace a mano (una sola por empleado).
- Al terminar la prueba: destildar "Permitir cargar a mano" en Asistencia → Ajustes.
- `docs/DESPLIEGUE.md`, sección *Agregar la asistencia*: respaldo, 008, sal, código, horario, PIN, tablet y vuelta atrás.
- `docs/SEGURIDAD.md`, sección *Asistencia*: clave de la tablet, PIN y sus límites.
- Tablet: Fully Kiosk Browser o "Agregar a pantalla principal" + fijación de pantalla, siempre enchufada.

## Riesgos aceptados

- **Sin foto, nada impide fichar por otro si se conoce su PIN.** El PIN es personal; Hoy muestra quién fichó y a qué
  hora. Conviene que la tablet esté a la vista de alguien.
- **Los PIN se pueden sacar de una tablet robada.** Para fichar sin internet la tablet guarda los hashes de los PIN; con
  5 dígitos son 100.000 combinaciones, que se prueban en segundos. El PIN solo sirve para fichar y la tablet se da de
  baja desde Ajustes (después conviene cambiar los PIN).
- **Tablet sin internet al liquidar**: las marcas pendientes no llegaron. Hoy lo avisa; liquidar después de que
  sincronice. Si llegan tarde, Fichajes las señala.
- **Repo público**: no subir `.env`, PIN ni datos reales en pruebas o documentos.

## Falta cargar (no cambia el plan)

- Horario exacto y minutos de tolerancia: se cargan en Asistencia → Ajustes (por defecto 08:00 a 17:00 y 5 minutos).
