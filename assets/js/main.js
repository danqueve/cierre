/**
 * main.js - System-wide Interactions
 * Handles Toasts, Confirmations, Form Validation, and Loading States.
 *
 * Seguridad: los mensajes se arman con textContent (nunca con innerHTML) y los datos
 * del servidor llegan como atributos data-* escapados, sin JavaScript en línea.
 */

// --- 1. TOAST NOTIFICATIONS ---
window.showToast = function(message, type = 'success') {
    const kind = ['success', 'error', 'info'].includes(type) ? type : 'info';
    let container = document.getElementById('toast-container');

    // Create container if it doesn't exist
    if (!container) {
        container = document.createElement('div');
        container.id = 'toast-container';
        container.className = 'toast-container';
        document.body.appendChild(container); // Append to body to ensure it's on top
    }

    // Icons (SVG fijos, sin datos del usuario)
    const svg = (inner) => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">' + inner + '</svg>';
    let icon;
    if (kind === 'success') icon = svg('<polyline points="20 6 9 17 4 12"></polyline>');
    else if (kind === 'error') icon = svg('<line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line>');
    else icon = svg('<line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line>');

    const toast = document.createElement('div');
    toast.className = `toast toast-${kind}`;
    toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');

    const iconWrap = document.createElement('span');
    iconWrap.className = 'toast-icon';
    iconWrap.innerHTML = icon;

    const content = document.createElement('div');
    content.className = 'toast-content';

    const title = document.createElement('div');
    title.className = 'toast-title';
    title.textContent = kind === 'success' ? 'Éxito' : (kind === 'error' ? 'Error' : 'Información');

    const text = document.createElement('div');
    text.className = 'toast-message';
    text.textContent = String(message);

    content.appendChild(title);
    content.appendChild(text);
    toast.appendChild(iconWrap);
    toast.appendChild(content);
    container.appendChild(toast);

    // Animation
    requestAnimationFrame(() => {
        toast.classList.add('show');
    });

    // Auto-dismiss
    setTimeout(() => {
        toast.classList.remove('show');
        setTimeout(() => {
            toast.remove();
        }, 400); // Wait for transition
    }, 5000);
}


// --- 2. CONFIRMACIONES: <form data-confirm="¿Seguro?"> ---
// Corre en la fase de captura y corta el evento, así el estado "cargando" de abajo no se aplica si se cancela.
document.addEventListener('submit', function(e) {
    const msg = e.target.getAttribute && e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) {
        e.preventDefault();
        e.stopPropagation();
    }
}, true);


// --- 3. GLOBAL FORM HANDLING (Validation & Loading) ---
document.addEventListener('DOMContentLoaded', function() {

    // Mensaje del servidor (flash) servido como atributo del contenedor
    const toastBox = document.getElementById('toast-container');
    if (toastBox && toastBox.dataset.toast) {
        showToast(toastBox.dataset.toast, toastBox.dataset.toastType || 'success');
    }

    // A. Validation Logic
    const inputs = document.querySelectorAll('input[required], select[required]');

    inputs.forEach(input => {
        input.addEventListener('blur', function() {
            validateInput(this);
        });

        input.addEventListener('input', function() {
            // Remove error immediately when user starts typing
            if (this.classList.contains('invalid')) {
                this.classList.remove('invalid');
            }
            // Optional: Validate valid state on input for positive feedback
            if (this.value.trim() !== '') {
               this.classList.add('valid');
            } else {
               this.classList.remove('valid');
            }
        });
    });

    function validateInput(input) {
        if (input.value.trim() === '') {
            input.classList.add('invalid');
            input.classList.remove('valid');
            // Shake animation triggered by class
        } else {
            input.classList.remove('invalid');
            input.classList.add('valid');
        }
    }

    // B. Loading State on Form Submit
    const forms = document.querySelectorAll('form');

    forms.forEach(form => {
        form.addEventListener('submit', function(e) {
            // Check basic validation first
            let isValid = true;
            const requiredInputs = this.querySelectorAll('[required]');

            requiredInputs.forEach(input => {
                if (input.value.trim() === '') {
                    validateInput(input);
                    isValid = false;
                }
            });

            if (!isValid) {
                e.preventDefault();
                showToast('Por favor, complete todos los campos obligatorios.', 'error');
                return;
            }

            // If valid, show loading state (salvo en formularios con data-no-loading, como "Salir")
            const btn = this.querySelector('button[type="submit"]');
            if (btn && !this.hasAttribute('data-no-loading')) {
                btn.classList.add('btn-loading');
                const originalText = btn.innerText;
                // Preserve width if possible
                btn.dataset.text = originalText;
                const hidden = document.createElement('span');
                hidden.style.visibility = 'hidden';
                hidden.textContent = originalText;
                btn.replaceChildren(hidden);
                // The spinner uses ::after via CSS, so we hide text but keep space
            }
        });
    });
});


// --- 4. COMPORTAMIENTOS POR ATRIBUTO ---
// La política de contenido no admite JavaScript en línea (onclick, onchange, <script> embebidos): el marcado solo
// lleva atributos y acá está el comportamiento.
//   data-autosubmit    campo que envía su formulario al cambiar (filtros de mes, año, zona, fecha)
//   data-print         botón que imprime la página
//   data-toggle-modal  botón que muestra u oculta el bloque con ese id (y enfoca su campo de contraseña)
//   <body data-auto-print="1">  imprime al abrir la página (vista de impresión)
document.addEventListener('change', function(e) {
    const campo = e.target;
    if (campo && campo.form && campo.hasAttribute && campo.hasAttribute('data-autosubmit')) {
        campo.form.submit();
    }
});

document.addEventListener('click', function(e) {
    const origen = e.target instanceof Element ? e.target : null;
    if (!origen) return;
    if (origen.closest('[data-print]')) {
        window.print();
        return;
    }
    const abre = origen.closest('[data-toggle-modal]');
    if (abre) {
        const bloque = document.getElementById(abre.getAttribute('data-toggle-modal'));
        if (bloque) {
            bloque.hidden = !bloque.hidden;
            const clave = bloque.querySelector('input[type=password]');
            if (!bloque.hidden && clave) clave.focus();
        }
    }
});


// --- 5. ÍCONOS, FAVICON E IMPRESIÓN AUTOMÁTICA ---
window.addEventListener('load', function() {
    if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
    }
    if (document.body && document.body.getAttribute('data-auto-print') === '1') {
        setTimeout(function() { window.print(); }, 500);
    }
});

document.addEventListener('DOMContentLoaded', function() {
    // Favicon: solo si la página no declara uno
    if (!document.querySelector('link[rel~="icon"]')) {
        const favicon = document.createElement('link');
        favicon.rel = 'icon';
        favicon.type = 'image/png';
        favicon.href = 'assets/img/logo.png';
        document.head.appendChild(favicon);
    }
});


// --- 6. MENÚ MÓVIL (includes/header.php) ---
document.addEventListener('DOMContentLoaded', function() {
    const boton   = document.getElementById('hamburgerBtn');
    const capa    = document.getElementById('mobileNavOverlay');
    const cerrar  = document.getElementById('mobileNavClose');
    if (!boton || !capa || !cerrar) return;

    function abrirMenu() {
        capa.classList.add('active');
        boton.classList.add('open');
        boton.setAttribute('aria-expanded', 'true');
        document.body.style.overflow = 'hidden';
    }
    function cerrarMenu() {
        capa.classList.remove('active');
        boton.classList.remove('open');
        boton.setAttribute('aria-expanded', 'false');
        document.body.style.overflow = '';
    }

    boton.addEventListener('click', abrirMenu);
    cerrar.addEventListener('click', cerrarMenu);
    capa.addEventListener('click', function(e) {
        if (e.target === capa) cerrarMenu();
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') cerrarMenu();
    });
});
