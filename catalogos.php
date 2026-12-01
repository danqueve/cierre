<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('catalogos.gestionar');
exigir_esquema($pdo, 3);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $tipo = $_POST['tipo'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $nombre = limpiar_texto($_POST['nombre'] ?? '', 50);
    $activo = isset($_POST['activo']) ? 1 : 0;

    if (!in_array($tipo, ['zona', 'empleado'], true) || $nombre === '') {
        flash_set('El nombre es obligatorio.', 'error');
    } else {
        $errores = [];
        if ($tipo === 'zona') {
            $porcentaje = validar_porcentaje($_POST['porcentaje_comision'] ?? '6', 'El porcentaje', $errores);
        } else {
            $valorHora = validar_importe($_POST['valor_hora'] ?? '', 'El valor hora', $errores);
        }
        if ($errores) {
            flash_set(implode(' ', $errores), 'error');
            header('Location: catalogos.php');
            exit;
        }

        try {
            $pdo->beginTransaction();
            $antes = null;
            if ($tipo === 'zona') {
                if ($id) {
                    $st = $pdo->prepare('SELECT * FROM zonas WHERE id = ?');
                    $st->execute([$id]); $antes = $st->fetch() ?: null;
                    $pdo->prepare('UPDATE zonas SET nombre = ?, porcentaje_comision = ?, activo = ? WHERE id = ?')
                        ->execute([$nombre, $porcentaje, $activo, $id]);
                } else {
                    $pdo->prepare('INSERT INTO zonas (nombre, porcentaje_comision, activo) VALUES (?, ?, ?)')
                        ->execute([$nombre, $porcentaje, $activo]);
                    $id = (int)$pdo->lastInsertId();
                }
                $st = $pdo->prepare('SELECT * FROM zonas WHERE id = ?');
                $st->execute([$id]); $despues = $st->fetch() ?: null;
            } else {
                $administrativo = isset($_POST['es_administrativo']) ? 1 : 0;
                if ($id) {
                    $st = $pdo->prepare('SELECT * FROM empleados WHERE id = ?');
                    $st->execute([$id]); $antes = $st->fetch() ?: null;
                    $pdo->prepare('UPDATE empleados SET nombre = ?, valor_hora = ?, es_administrativo = ?, activo = ? WHERE id = ?')
                        ->execute([$nombre, $valorHora ?: null, $administrativo, $activo, $id]);
                } else {
                    $pdo->prepare('INSERT INTO empleados (nombre, valor_hora, es_administrativo, activo) VALUES (?, ?, ?, ?)')
                        ->execute([$nombre, $valorHora ?: null, $administrativo, $activo]);
                    $id = (int)$pdo->lastInsertId();
                }
                $st = $pdo->prepare('SELECT * FROM empleados WHERE id = ?');
                $st->execute([$id]); $despues = $st->fetch() ?: null;
            }
            // Si cambió el nombre, se actualiza también en los cierres ya cargados (solo el texto) para no partir el historial
            $renombrados = ($antes && $antes['nombre'] !== $nombre) ? propagar_nombre_catalogo($pdo, $tipo, $id, $nombre) : 0;
            auditar(
                $pdo,
                $id && $antes ? 'editar_catalogo' : 'crear_catalogo',
                $tipo,
                $id,
                $antes,
                $despues,
                'Administración de catálogos' . ($renombrados > 0 ? ' · nombre actualizado en ' . $renombrados . ' cierres' : '')
            );
            $pdo->commit();
            flash_set('Catálogo actualizado correctamente.' . ($renombrados > 0 ? ' El nombre también se actualizó en ' . $renombrados . ' cierres ya cargados.' : ''));
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[cierres] catalogos.php: ' . $e->getMessage());
            flash_set('No se pudo guardar. Revisá que el nombre no esté repetido.', 'error');
        }
    }
    header('Location: catalogos.php');
    exit;
}

$zonas = $pdo->query('SELECT * FROM zonas ORDER BY activo DESC, orden, nombre')->fetchAll();
$empleados = $pdo->query('SELECT * FROM empleados ORDER BY activo DESC, orden, nombre')->fetchAll();
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Catálogos</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="imp-main">
    <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>
    <div class="imp-page">
        <div class="imp-dash-head">
            <div class="imp-page-head"><span class="imp-kicker sage">Administración</span><h1>Zonas y empleados</h1></div>
        </div>
        <section class="imp-section">
            <h2>Zonas</h2>
            <?php foreach ($zonas as $z): ?>
                <form method="POST" class="imp-row" style="margin-bottom:8px;">
                    <?= csrf_field() ?><input type="hidden" name="tipo" value="zona"><input type="hidden" name="id" value="<?= (int)$z['id'] ?>">
                    <input class="input" name="nombre" value="<?= e($z['nombre']) ?>" required style="max-width:260px">
                    <input class="input" name="porcentaje_comision" type="number" min="0" max="100" step="0.01" value="<?= e($z['porcentaje_comision']) ?>" style="max-width:120px">
                    <label><input type="checkbox" name="activo" <?= $z['activo'] ? 'checked' : '' ?>> Activo</label>
                    <button class="btn btn-secondary" type="submit">Guardar</button>
                </form>
            <?php endforeach; ?>
            <form method="POST" class="imp-row">
                <?= csrf_field() ?><input type="hidden" name="tipo" value="zona">
                <input class="input" name="nombre" placeholder="Nueva zona" required style="max-width:260px">
                <input class="input" name="porcentaje_comision" type="number" min="0" max="100" step="0.01" value="6" style="max-width:120px">
                <label><input type="checkbox" name="activo" checked> Activo</label>
                <button class="btn btn-primary" type="submit">Agregar zona</button>
            </form>
        </section>
        <section class="imp-section">
            <h2>Empleados</h2>
            <?php foreach ($empleados as $e): ?>
                <form method="POST" class="imp-row" style="margin-bottom:8px;">
                    <?= csrf_field() ?><input type="hidden" name="tipo" value="empleado"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                    <input class="input" name="nombre" value="<?= e($e['nombre']) ?>" required style="max-width:260px">
                    <input class="input" name="valor_hora" type="number" min="0" step="0.01" value="<?= e($e['valor_hora'] ?? '') ?>" placeholder="Valor hora" style="max-width:120px">
                    <label><input type="checkbox" name="es_administrativo" <?= $e['es_administrativo'] ? 'checked' : '' ?>> Administrativo</label>
                    <label><input type="checkbox" name="activo" <?= $e['activo'] ? 'checked' : '' ?>> Activo</label>
                    <button class="btn btn-secondary" type="submit">Guardar</button>
                </form>
            <?php endforeach; ?>
            <form method="POST" class="imp-row">
                <?= csrf_field() ?><input type="hidden" name="tipo" value="empleado">
                <input class="input" name="nombre" placeholder="Nuevo empleado" required style="max-width:260px">
                <input class="input" name="valor_hora" type="number" min="0" step="0.01" placeholder="Valor hora" style="max-width:120px">
                <label><input type="checkbox" name="es_administrativo"> Administrativo</label>
                <label><input type="checkbox" name="activo" checked> Activo</label>
                <button class="btn btn-primary" type="submit">Agregar empleado</button>
            </form>
        </section>
    </div>
</main>
</body>
</html>
