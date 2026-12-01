<?php
/**
 * URL de un archivo propio (CSS o JavaScript) con la fecha de su última modificación: "assets/js/main.js?v=1764600000".
 *
 * Cada vez que el archivo cambia (por ejemplo con un git pull) la URL es otra y los navegadores bajan la versión nueva.
 * Sin esto el servidor los deja en caché hasta 7 días: con un main.js viejo guardado, los botones que dependen del
 * JavaScript nuevo (menú, imprimir, cambio de rol) dejarían de andar hasta que venza la caché.
 * Se usa solo con rutas fijas escritas en el código, nunca con datos del usuario.
 */
function asset(string $ruta): string
{
    $archivo = dirname(__DIR__) . '/' . $ruta;
    return $ruta . '?v=' . (is_file($archivo) ? (int)filemtime($archivo) : 0);
}
