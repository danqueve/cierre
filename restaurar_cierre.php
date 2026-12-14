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
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$version = filter_var($_POST['version'] ?? null, FILTER_VALIDATE_INT);
$mes = filter_var($_POST['mes'] ?? null, FILTER_VALIDATE_INT);
$anio = filter_var($_POST['anio'] ?? null, FILTER_VALIDATE_INT);
$motivo = is_string($_POST['motivo'] ?? null) ? $_POST['motivo'] : '';
if ($mes === false || $mes === null || $mes < 1 || $mes > 12) {
    $mes = (int)date('n');
}
if ($anio === false || $anio === null || $anio < 2000 || $anio > 2100) {
    $anio = (int)date('Y');
}
try {
    if ($id === false || $version === false) {
        throw new InvalidArgumentException('El cierre o su versión no son válidos.');
    }
    // Hay que mirarlo antes: al restaurar se borra la fecha de anulación
    $marcasCambiadas = migracion_aplicada($pdo, ESQUEMA_ASISTENCIA) && asis_marcas_cambiadas_desde_anulacion($pdo, (int)$id);
    restaurar_cierre($pdo, (int)$id, (int)$version, $motivo);
    if ($marcasCambiadas) {
        flash_set('Liquidación restaurada con los horarios de antes. Ojo: las marcas de esa semana cambiaron después de anularla. Si no coinciden, anulala y volvé a liquidar desde Fichajes.', 'info');
    } else {
        flash_set('Liquidación restaurada correctamente.');
    }
} catch (PDOException $e) {
    error_log('[cierres] restaurar_cierre id=' . (int)$id . ': ' . $e->getMessage());
    flash_set('No se pudo restaurar la liquidación. Revisá si ya existe un cierre vigente para esa semana.', 'error');
} catch (InvalidArgumentException | RuntimeException $e) {
    flash_set($e->getMessage(), 'error');
}

header('Location: ' . $volver . '?' . http_build_query(['anulados' => 1, 'mes' => $mes, 'anio' => $anio]));
exit;
