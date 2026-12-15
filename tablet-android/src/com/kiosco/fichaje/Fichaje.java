package com.kiosco.fichaje;

import android.net.Uri;

final class Fichaje {
    /**
     * Página de fichaje con su "#activar=...": la página guarda el token de la tablet y lo saca de la dirección.
     * Se reaplica en cada arranque, así la tablet se reactiva sola si se borran los datos de la app.
     * Config.URL lo genera build.sh a partir de activacion.local (que no se sube al repositorio).
     */
    static final String URL = Config.URL;

    /** Solo se navega dentro de este dominio; cualquier otro enlace se ignora. */
    static final String HOST = Uri.parse(URL).getHost();

    static final String TAG = "Fichaje";

    private Fichaje() {}
}
