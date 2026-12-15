# App de la tablet de fichaje (Android)

App Android mínima que muestra la pantalla de fichaje (`kiosco/`) a pantalla completa, sin barra de direcciones, y
que ocupa el lugar del escritorio de la tablet. Es una alternativa a Chrome o a Fully Kiosk Browser
(`docs/DESPLIEGUE.md`, *Agregar la asistencia*). **No es parte del sitio: esta carpeta no se sube al servidor.**

Se probó en una tablet X_View Q7 (Allwinner, Android 14, sin root). Funciona desde Android 6.

## Qué hace

- **Arranca sola al encender**: es la app de Inicio, así que Android la abre directamente. No hay pantalla de bloqueo
  ni escritorio de por medio.
- **Modo kiosco**: el botón Inicio vuelve siempre al fichaje y Atrás no hace nada. La barra de estado y los botones
  solo aparecen un momento al deslizar desde un borde.
- **No sale del sitio**: cualquier enlace a otro dominio se ignora.
- **Pantalla siempre encendida** mientras la app está abierta.
- **Sin internet**: la pantalla del kiosco sigue funcionando gracias a su service worker y su cola de marcas. Si ni
  siquiera llegó a cargar nunca, muestra "Sin conexión" y reintenta cada 10 segundos.
- **Se reactiva sola**: abre siempre el enlace con `#activar=…`, así que si se borran los datos de la app la tablet
  vuelve a quedar activada (mientras no se la dé de baja en *Asistencia → Ajustes*).

Usa el WebView del sistema (el mismo motor que Chrome), con almacenamiento propio: la activación y las marcas
pendientes viven en la app, no en Chrome.

## El enlace de activación y la clave de firma no se suben

- `activacion.local`: el enlace de *Asistencia → Ajustes → Activar una tablet*. **Es la clave de la tablet ante la
  API**, y el repositorio es público. `build.sh` lo lee y lo mete en la app al compilar. Formato en
  `activacion.example`.
- `clave-firma.jks`: con ella se firma la app. Android solo acepta actualizaciones firmadas con la misma clave; si se
  pierde, hay que desinstalar la app para poner una nueva, y se pierden las marcas que todavía no se enviaron.
  **Guardá una copia aparte.**

Los dos están en `.gitignore`, junto con lo que genera la compilación (`build/`, `*.apk`).

## Compilar

```bash
sudo apt install openjdk-17-jdk-headless android-sdk-platform-23 aapt dalvik-exchange zipalign apksigner adb
cp activacion.example activacion.local   # y pegar ahí el enlace de activación
./build.sh                               # genera fichaje.apk
```

## Preparar una tablet

1. En la tablet: *Ajustes → Acerca de la tablet* → tocar 7 veces *Número de compilación*; después *Ajustes → Sistema →
   Opciones de desarrollador → Depuración USB*.
2. Conectarla por USB a la PC y aceptar **Permitir depuración USB** (marcar "permitir siempre").
3. `./configurar-tablet.sh`. Instala la app, la deja como Inicio, mantiene la pantalla encendida enchufada, saca la
   pantalla de bloqueo si es solo de deslizar y, en tablets Allwinner, abre *Gestión tras bambalinas* para permitir la
   app (ver abajo).
4. Reiniciar la tablet: tiene que arrancar directo en el reloj con *En línea*.

Para **actualizar** la app alcanza con `./build.sh && adb install -r fichaje.apk`.

## Administrar la tablet ya instalada

- **Entrar a Ajustes**: deslizar desde arriba hasta bajar el panel y tocar ⚙.
- **Volver al escritorio normal de Android**: *Ajustes → Aplicaciones → Aplicaciones predeterminadas → App de inicio*,
  o `adb shell cmd package set-home-activity com.android.launcher3/com.android.searchlauncher.SearchLauncher`.
- **Volver a poner el kiosco**: `adb shell cmd package set-home-activity com.kiosco.fichaje/.KioscoActivity`.
- **Ver qué pasó** (errores de carga): `adb logcat -s Fichaje`.

## Tablets Allwinner (X_View y similares)

- Traen un administrador de segundo plano propio ("Awbms") que no deja arrancar solas a las apps que no estén
  permitidas en *Gestión tras bambalinas* (`com.softwinner.awmanager`). Para ver la lista:
  `adb shell dumpsys background whitelist`.
- `adb reboot` reinicia sin el apagado normal y puede perder ajustes recién cambiados con `appops`. Para probar
  arranques conviene `adb shell svc power reboot`, o correr `adb shell appops write-settings` antes.

## Por qué una app y no Chrome

Se probó primero abrir Chrome al encender (con una app que escuchaba el arranque) y se descartó: Android 14 frena que
una app abra otra desde segundo plano, Chrome suma una pestaña cada vez que arranca en frío con una dirección, muestra
sus propios avisos (actualizaciones, "versión para ordenadores") y a veces el escritorio quedaba por encima. Como app de
Inicio nada de eso aplica.
