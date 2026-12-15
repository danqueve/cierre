#!/usr/bin/env bash
# Compila fichaje.apk sin Gradle ni Android Studio.
# Requiere (Ubuntu/Debian):
#   sudo apt install openjdk-17-jdk-headless android-sdk-platform-23 aapt dalvik-exchange zipalign apksigner
set -euo pipefail
cd "$(dirname "$0")"

ANDROID_JAR=/usr/lib/android-sdk/platforms/android-23/android.jar
DX=$(command -v dx || command -v dalvik-exchange || true)
[ -f "$ANDROID_JAR" ] || { echo "Falta $ANDROID_JAR (paquete android-sdk-platform-23)" >&2; exit 1; }
[ -n "$DX" ] || { echo "Falta dx (paquete dalvik-exchange)" >&2; exit 1; }

# El enlace de activación es la clave de la tablet ante la API: vive en activacion.local, que git ignora.
if [ ! -f activacion.local ]; then
  echo "Falta activacion.local: copiá activacion.example y pegá el enlace de Asistencia → Ajustes → Activar una tablet" >&2
  exit 1
fi
URL=$(tr -d '[:space:]' < activacion.local)
FORMATO='^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?(#activar=[a-f0-9]{48})?$'
if ! [[ "$URL" =~ $FORMATO ]]; then
  echo "activacion.local no tiene un enlace válido (https://tu-sitio/kiosco/#activar=<48 caracteres>)" >&2
  exit 1
fi
[[ "$URL" == *"#activar="* ]] || echo "Aviso: el enlace no trae #activar=…: la tablet va a pedir que la activen" >&2

rm -rf build && mkdir -p build/obj build/gen/com/kiosco/fichaje
cat > build/gen/com/kiosco/fichaje/Config.java <<JAVA
package com.kiosco.fichaje;

/** Generado por build.sh a partir de activacion.local. No editar ni subir al repositorio. */
final class Config {
    static final String URL = "$URL";

    private Config() {}
}
JAVA

javac --release 8 -Xlint:-options -cp "$ANDROID_JAR" -d build/obj \
  src/com/kiosco/fichaje/*.java build/gen/com/kiosco/fichaje/Config.java
"$DX" --dex --output=build/classes.dex build/obj
aapt package -f -M AndroidManifest.xml -I "$ANDROID_JAR" -F build/sin-firmar.apk
(cd build && aapt add sin-firmar.apk classes.dex >/dev/null)
zipalign -f 4 build/sin-firmar.apk build/alineado.apk

# Clave de firma: se crea una sola vez. Android solo acepta actualizaciones firmadas con la misma clave,
# así que hay que guardarla aparte (git la ignora). La contraseña se puede cambiar con FICHAJE_KS_PASS.
KS_PASS="${FICHAJE_KS_PASS:-fichaje}"
if [ ! -f clave-firma.jks ]; then
  keytool -genkeypair -keystore clave-firma.jks -storepass "$KS_PASS" -keypass "$KS_PASS" \
    -alias fichaje -keyalg RSA -keysize 2048 -validity 36500 -dname "CN=Fichaje Kiosco" >/dev/null 2>&1
  echo "Se creó clave-firma.jks: guardá una copia en un lugar seguro" >&2
fi
apksigner sign --ks clave-firma.jks --ks-pass "pass:$KS_PASS" --ks-key-alias fichaje \
  --out fichaje.apk build/alineado.apk
apksigner verify fichaje.apk && echo "OK -> $(pwd)/fichaje.apk"
