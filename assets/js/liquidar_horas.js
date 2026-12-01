/**
 * liquidar_horas.js - Recibo de jornales (liquidar_horas.php): exporta el recibo a PDF cuando se abre con ?export=1.
 * Los datos del servidor llegan como atributos data-* (escapados), nunca pegados dentro del JavaScript.
 * Usa html2pdf (assets/vendor), que se carga antes que este archivo.
 */
window.addEventListener('load', function() {
    if (document.body.dataset.autoExport !== '1') return;

    const element = document.querySelector('.sheet');
    const nombre = (element.dataset.exportNombre || 'empleado').replace(/[^\w.-]+/g, '_');
    const fecha  = element.dataset.exportFecha || '';
    const opt = {
        margin:     0,
        filename:   'Liquidacion-' + nombre + '-' + fecha + '.pdf',
        image:      { type: 'jpeg', quality: 0.98 },
        html2canvas:{ scale: 2, useCORS: true, letterRendering: true },
        jsPDF:      { unit: 'mm', format: 'a4', orientation: 'portrait' }
    };
    element.classList.add('exporting');
    html2pdf().set(opt).from(element).save().then(function() { element.classList.remove('exporting'); });
});
