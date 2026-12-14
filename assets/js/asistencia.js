/**
 * Asistencia → Ajustes: completa el enlace de activación de la tablet y lo copia.
 *
 *   data-url-absoluta   campo con una ruta relativa: se reemplaza por la dirección completa que ve el navegador
 *   data-copiar="id"    botón que copia el contenido de ese campo
 */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-url-absoluta]').forEach(function (campo) {
        campo.value = new URL(campo.value, window.location.href).href;
    });

    document.addEventListener('click', function (e) {
        const boton = e.target instanceof Element ? e.target.closest('[data-copiar]') : null;
        if (!boton) return;
        const campo = document.getElementById(boton.getAttribute('data-copiar'));
        if (!campo) return;

        const aMano = function () {
            // Sin https el navegador no deja escribir en el portapapeles: queda seleccionado para copiarlo
            campo.focus();
            campo.select();
            const copiado = document.execCommand && document.execCommand('copy');
            window.showToast(copiado ? 'Enlace copiado.' : 'Seleccionado: copialo desde el menú.', copiado ? 'success' : 'info');
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(campo.value).then(function () {
                window.showToast('Enlace copiado.');
            }, aMano);
        } else {
            aMano();
        }
    });
});
