<?php
require __DIR__ . '/includes/db.php';
requiere_login();

// Con cambio obligatorio (cuenta con clave vieja o reseteada por un admin) no se puede usar nada más hasta cambiarla.
$forzado = !empty($_SESSION['debe_cambiar_password']);
$aviso   = null;   // ['m' => texto, 't' => tipo] para el toast

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $actual  = (string)($_POST['actual'] ?? '');
    $nueva   = (string)($_POST['nueva'] ?? '');
    $repetir = (string)($_POST['repetir'] ?? '');

    $st = $pdo->prepare('SELECT id, username, password FROM usuarios WHERE id = ?');
    $st->execute([(int)$_SESSION['user_id']]);
    $u = $st->fetch();
    // Mismo límite de intentos que el login, con otra clave para no mezclarlos
    $clave = 'cp:' . mb_strtolower(mb_substr((string)($u['username'] ?? ''), 0, 40));

    if (!$u) {
        $aviso = ['m' => 'No se encontró tu usuario.', 't' => 'error'];
    } elseif (login_bloqueado($pdo, $clave)) {
        $aviso = ['m' => 'Demasiados intentos fallidos. Esperá ' . LOGIN_VENTANA_MIN . ' minutos y probá de nuevo.', 't' => 'error'];
    } elseif (!password_verify($actual, $u['password'])) {
        login_registrar($pdo, $clave, false);
        $aviso = ['m' => 'La contraseña actual no es correcta.', 't' => 'error'];
    } elseif ($nueva !== $repetir) {
        $aviso = ['m' => 'La contraseña nueva y su repetición no coinciden.', 't' => 'error'];
    } elseif ($nueva === $actual) {
        $aviso = ['m' => 'La contraseña nueva tiene que ser distinta de la actual.', 't' => 'error'];
    } elseif (($errPass = validar_password($nueva, $u['username'])) !== null) {
        $aviso = ['m' => $errPass, 't' => 'error'];
    } else {
        $hash = password_hash($nueva, PASSWORD_DEFAULT);
        $pdo->beginTransaction();
        try {
            if (esquema_version($pdo) >= 1) {
                $pdo->prepare('UPDATE usuarios SET password = ?, debe_cambiar_password = 0 WHERE id = ?')->execute([$hash, $u['id']]);
            } else {
                $pdo->prepare('UPDATE usuarios SET password = ? WHERE id = ?')->execute([$hash, $u['id']]);
            }
            auditar($pdo, 'cambiar_password', 'usuario', (int)$u['id'], null, ['username' => $u['username'], 'era_obligatorio' => $forzado]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        login_registrar($pdo, $clave, true);

        // Cambió una credencial: sesión y token nuevos
        session_regenerate_id(true);
        unset($_SESSION['csrf_token'], $_SESSION['form_tokens']);
        $_SESSION['debe_cambiar_password'] = false;

        flash_set('Contraseña actualizada correctamente.');
        header('Location: ' . pagina_inicio());
        exit;
    }
}

$aviso = $aviso ?? flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cambiar contraseña - Imperio Cierres</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <?= toast_container($aviso['m'] ?? null, $aviso['t'] ?? 'success') ?>

        <div class="imp-page">
            <div class="imp-page-head">
                <span class="imp-kicker">Mi cuenta</span>
                <h1>Cambiar contraseña</h1>
                <p><?= $forzado
                    ? 'Por seguridad tenés que elegir una contraseña propia antes de seguir usando el sistema.'
                    : 'Usá al menos 10 caracteres y no repitas la de otros sitios.' ?></p>
            </div>

            <form method="POST" class="imp-section imp-form-narrow" autocomplete="off">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="actual">Contraseña actual</label>
                    <input type="password" id="actual" name="actual" class="input on-light" required autocomplete="current-password">
                </div>
                <div class="field">
                    <label for="nueva">Contraseña nueva</label>
                    <input type="password" id="nueva" name="nueva" class="input on-light" required minlength="10" maxlength="72" autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="repetir">Repetir contraseña nueva</label>
                    <input type="password" id="repetir" name="repetir" class="input on-light" required minlength="10" maxlength="72" autocomplete="new-password">
                </div>
                <div class="imp-row">
                    <button type="submit" class="btn btn-primary" style="min-height:44px;">Guardar contraseña</button>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
