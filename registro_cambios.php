<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('auditoria.ver');
exigir_esquema($pdo, 2);

$errores = [];
$condiciones = [];
$parametros = [];
$filtros = [
    'entidad' => '',
    'entidad_id' => '',
    'accion' => '',
    'usuario_id' => '',
    'desde' => '',
    'hasta' => '',
];

foreach (['entidad', 'accion'] as $campo) {
    $valor = $_GET[$campo] ?? '';
    if (is_string($valor)) {
        $filtros[$campo] = trim(mb_substr($valor, 0, 40));
        if ($filtros[$campo] !== '') {
            $condiciones[] = "$campo = ?";
            $parametros[] = $filtros[$campo];
        }
    }
}

foreach (['entidad_id', 'usuario_id'] as $campo) {
    $valor = $_GET[$campo] ?? '';
    if ($valor === '') {
        continue;
    }
    $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        $errores[] = 'Los filtros de ID deben ser enteros positivos.';
        continue;
    }
    $filtros[$campo] = (string)$id;
    $condiciones[] = "$campo = ?";
    $parametros[] = $id;
}

foreach (['desde', 'hasta'] as $campo) {
    $valor = $_GET[$campo] ?? '';
    if ($valor === '') {
        continue;
    }
    if (!is_string($valor) || !fecha_valida($valor)) {
        $errores[] = 'Las fechas del filtro deben tener formato válido AAAA-MM-DD.';
        continue;
    }
    $filtros[$campo] = $valor;
    if ($campo === 'desde') {
        $condiciones[] = 'creado_en >= ?';
        $parametros[] = $valor . ' 00:00:00';
    } else {
        $condiciones[] = 'creado_en <= ?';
        $parametros[] = $valor . ' 23:59:59';
    }
}

if ($filtros['desde'] !== '' && $filtros['hasta'] !== '' && $filtros['desde'] > $filtros['hasta']) {
    $errores[] = 'La fecha inicial no puede ser posterior a la fecha final.';
}

$registros = [];
if (!$errores) {
    $where = $condiciones ? ' WHERE ' . implode(' AND ', $condiciones) : '';
    $st = $pdo->prepare(
        'SELECT id, usuario_id, usuario_nombre, accion, entidad, entidad_id, antes, despues, motivo, ip, creado_en
           FROM auditoria' . $where . '
          ORDER BY id DESC
          LIMIT 100'
    );
    $st->execute($parametros);
    $registros = $st->fetchAll();
}

$formatoJson = static function ($json): string {
    if (!is_string($json) || $json === '') {
        return 'Sin datos';
    }
    $valor = json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return $json;
    }
    return (string)json_encode($valor, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Registro de cambios</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="imp-main">
    <div class="imp-page">
        <div class="imp-page-head">
            <span class="imp-kicker sage">Administración</span>
            <h1>Registro de cambios</h1>
            <p>Auditoría de acciones con estado anterior, estado posterior y motivo. Se muestran hasta 100 resultados por consulta.</p>
        </div>

        <?php if ($errores): ?>
            <div class="imp-errores" role="alert">
                <ul><?php foreach ($errores as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <form method="GET" class="imp-section" style="margin-bottom:16px;">
            <div class="imp-row">
                <label class="field">Entidad
                    <input class="input on-light" type="text" name="entidad" maxlength="40" value="<?= e($filtros['entidad']) ?>" placeholder="cierre, zona…">
                </label>
                <label class="field">ID entidad
                    <input class="input on-light" type="number" min="1" name="entidad_id" value="<?= e($filtros['entidad_id']) ?>">
                </label>
                <label class="field">Acción
                    <input class="input on-light" type="text" name="accion" maxlength="40" value="<?= e($filtros['accion']) ?>" placeholder="anular_cierre…">
                </label>
                <label class="field">ID usuario
                    <input class="input on-light" type="number" min="1" name="usuario_id" value="<?= e($filtros['usuario_id']) ?>">
                </label>
                <label class="field">Desde
                    <input class="input on-light" type="date" name="desde" value="<?= e($filtros['desde']) ?>">
                </label>
                <label class="field">Hasta
                    <input class="input on-light" type="date" name="hasta" value="<?= e($filtros['hasta']) ?>">
                </label>
                <button class="btn btn-primary" type="submit">Filtrar</button>
                <a class="btn btn-secondary" href="registro_cambios.php">Limpiar</a>
            </div>
        </form>

        <?php if (!$registros && !$errores): ?>
            <p class="imp-empty">No se encontraron cambios con esos filtros.</p>
        <?php endif; ?>

        <?php foreach ($registros as $registro): ?>
            <article class="imp-section" style="margin-bottom:12px;">
                <div class="imp-row" style="justify-content:space-between;">
                    <div>
                        <span class="imp-kicker sage"><?= e($registro['accion']) ?></span>
                        <h2><?= e($registro['entidad']) ?> #<?= e((string)($registro['entidad_id'] ?? '—')) ?></h2>
                    </div>
                    <div style="text-align:right;">
                        <strong><?= e($registro['usuario_nombre'] ?? 'Usuario sin registro') ?></strong>
                        <div><?= e($registro['creado_en']) ?></div>
                        <?php if ($registro['usuario_id'] !== null): ?><small>ID usuario <?= (int)$registro['usuario_id'] ?></small><?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($registro['motivo'])): ?>
                    <p><strong>Motivo:</strong> <?= e($registro['motivo']) ?></p>
                <?php endif; ?>
                <?php if (!empty($registro['ip'])): ?>
                    <p><small>IP registrada: <?= e($registro['ip']) ?></small></p>
                <?php endif; ?>
                <details>
                    <summary>Ver estado anterior y posterior</summary>
                    <div class="imp-row" style="align-items:flex-start;">
                        <div class="field" style="flex:1 1 320px;">
                            <strong>Antes</strong>
                            <pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:420px;overflow:auto;"><?= e($formatoJson($registro['antes'])) ?></pre>
                        </div>
                        <div class="field" style="flex:1 1 320px;">
                            <strong>Después</strong>
                            <pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:420px;overflow:auto;"><?= e($formatoJson($registro['despues'])) ?></pre>
                        </div>
                    </div>
                </details>
            </article>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
