<?php
require __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/consolidar.php';
requiere_permiso('cierres.anular');
exigir_esquema($pdo, 4);

$volver = (($_POST['from'] ?? '') === 'horas') ? 'historial_horas.php' : 'historial.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: historial.php');
    exit;
}

csrf_verify();
if (!form_token_consumir()) {
    flash_set('Este formulario ya se procesó. Actualizá el historial antes de continuar.', 'error');
    header('Location: ' . $volver);
    exit;
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$version = filter_var($_POST['version'] ?? null, FILTER_VALIDATE_INT);
$motivo = is_string($_POST['motivo'] ?? null) ? $_POST['motivo'] : '';
try {
    if ($id === false || $version === false) {
        throw new InvalidArgumentException('El cierre o su versión no son válidos.');
    }
    anular_cierre($pdo, (int)$id, (int)$version, $motivo);
    flash_set('Liquidación anulada. Sus datos se conservaron y se pueden restaurar desde el historial.');
} catch (PDOException $e) {
    error_log('[cierres] anular_cierre id=' . (int)$id . ': ' . $e->getMessage());
    flash_set('No se pudo anular la liquidación. No se aplicaron cambios.', 'error');
} catch (InvalidArgumentException | RuntimeException $e) {
    flash_set($e->getMessage(), 'error');
}

header('Location: ' . $volver);
exit;
