<?php
/** Pestañas de las pantallas de Asistencia. La incluyen asistencia.php, fichajes.php y asistencia_ajustes.php. */
$pestanas = ['asistencia.php' => 'Hoy', 'fichajes.php' => 'Fichajes'];
if (puede('asistencia.gestionar')) {
    $pestanas['asistencia_ajustes.php'] = 'Ajustes';
}
?>
<div class="seg imp-tabs imp-asis-tabs no-print" role="navigation" aria-label="Asistencia">
    <?php foreach ($pestanas as $href => $texto): ?>
        <a class="seg-opt<?= pagina_actual() === $href ? ' on' : '' ?>" href="<?= $href ?>"<?= pagina_actual() === $href ? ' aria-current="page"' : '' ?>><?= $texto ?></a>
    <?php endforeach; ?>
</div>
