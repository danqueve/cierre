<?php
require __DIR__ . '/includes/db.php';

// Solo administradores pueden eliminar
requiere_rol('admin');

// Página de retorno (lista blanca)
$volver = (($_POST['from'] ?? '') === 'horas') ? 'historial_horas.php' : 'historial.php';

// Solo por POST con token CSRF: un enlace o una imagen ajena no puede borrar nada
// (y el token ya no viaja en la URL, donde quedaba en el historial del navegador y en los logs).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: historial.php');
    exit;
}
csrf_verify();

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    flash_set('No se pudo eliminar: la liquidación no es válida.', 'error');
    header('Location: ' . $volver);
    exit;
}

try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM detalles_diarios WHERE cierre_id = ?")->execute([$id]);
    $borrar = $pdo->prepare("DELETE FROM cierres_semanales WHERE id = ?");
    $borrar->execute([$id]);
    $pdo->commit();

    if ($borrar->rowCount() > 0) {
        flash_set('Liquidación eliminada correctamente.');
    } else {
        flash_set('No se encontró la liquidación: ya estaba eliminada.', 'error');
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[cierres] eliminar_cierre id=' . $id . ': ' . $e->getMessage());
    flash_set('No se pudo eliminar la liquidación. Probá de nuevo o avisale al administrador.', 'error');
}

header('Location: ' . $volver);
exit;
