#!/usr/bin/env bash
# Deja una tablet Android como kiosco de fichaje.
# Requiere adb y la tablet conectada por USB con la depuración USB autorizada (adb devices -> "device").
set -euo pipefail
cd "$(dirname "$0")"
APP=com.kiosco.fichaje

[ -f fichaje.apk ] || { echo "Primero compilá la app con ./build.sh" >&2; exit 1; }
[ "$(adb get-state 2>/dev/null)" = "device" ] || { echo "No hay una tablet autorizada por adb (mirá adb devices)" >&2; exit 1; }

echo "1. Instalando la app…"
adb install -r fichaje.apk

echo "2. Fichaje como pantalla de inicio (se abre sola al encender y el botón Inicio vuelve a ella)…"
adb shell cmd package set-home-activity "$APP/.KioscoActivity"

echo "3. Pantalla siempre encendida mientras esté enchufada…"
adb shell settings put global stay_on_while_plugged_in 7

echo "4. Pantalla de bloqueo…"
if adb shell locksettings verify 2>&1 | grep -q "verified successfully"; then
  # Imprime un error de Java inofensivo después de aplicar el cambio
  adb shell locksettings set-disabled true >/dev/null 2>&1 || true
  echo "   desactivada (no tenía PIN ni contraseña)"
else
  echo "   la tablet tiene PIN o contraseña: no se toca. Sacalo a mano si querés que el fichaje aparezca al encender."
fi

echo "5. Sin el aviso de \"Modo de pantalla completa\"…"
adb shell settings put secure immersive_mode_confirmations confirmed

echo "6. Abriendo el fichaje…"
adb shell input keyevent KEYCODE_HOME

if adb shell pm list packages | grep -q com.softwinner.awmanager; then
  echo "7. Tablet Allwinner: en la pantalla que se abrió (Gestión tras bambalinas) activá \"Fichaje\" y tocá Inicio."
  adb shell am start -n com.softwinner.awmanager/.AwManager >/dev/null
fi

echo "Listo. Reiniciá la tablet para comprobar que arranca directo en el fichaje."
