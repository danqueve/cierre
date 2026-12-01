<?php
require __DIR__ . '/includes/db.php';

// Seguridad: solo quien puede gestionar usuarios (ver PERMISOS en includes/auth.php)
requiere_permiso('usuarios.gestionar');

// Con la migración 001 aplicada, las cuentas nuevas y las contraseñas reseteadas por un admin
// obligan a elegir una clave propia en el primer ingreso.
$schema_ok = esquema_version($pdo) >= 1;

// ═══════════════════════════════════════════════════════
//  PROCESAR ACCIONES POST (Post/Redirect/Get)
// ═══════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action   = $_POST['action'] ?? 'create';
    $mensaje  = '';
    $msg_type = 'success';

    // --- CREAR USUARIO ---
    if ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $rol      = (string)($_POST['rol'] ?? '');

        if (!isset(ROLES[$rol])) {
            $mensaje = "Rol inválido.";
            $msg_type = 'error';
        } elseif (!validar_username($username)) {
            $mensaje = "El usuario debe tener entre 3 y 30 caracteres: letras, números, punto, guion o guion bajo.";
            $msg_type = 'error';
        } elseif (($errPass = validar_password($password, $username)) !== null) {
            $mensaje = $errPass;
            $msg_type = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $mensaje = "El usuario '" . $username . "' ya existe.";
                $msg_type = 'error';
            } else {
                $hashed = password_hash($password, PASSWORD_DEFAULT);
                try {
                    $pdo->beginTransaction();
                    if ($schema_ok) {
                        $pdo->prepare("INSERT INTO usuarios (username, password, rol, debe_cambiar_password) VALUES (?, ?, ?, 1)")
                            ->execute([$username, $hashed, $rol]);
                    } else {
                        $pdo->prepare("INSERT INTO usuarios (username, password, rol) VALUES (?, ?, ?)")
                            ->execute([$username, $hashed, $rol]);
                    }
                    auditar($pdo, 'crear_usuario', 'usuario', (int)$pdo->lastInsertId(), null, ['username' => $username, 'rol' => $rol]);
                    $pdo->commit();
                    $mensaje = "Usuario '" . $username . "' creado exitosamente." . ($schema_ok ? " Va a elegir su propia contraseña al ingresar." : "");
                } catch (\PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('[cierres] crear_usuario create: ' . $e->getMessage());
                    $mensaje = "No se pudo crear el usuario. Si ya existe uno igual, elegí otro nombre.";
                    $msg_type = 'error';
                }
            }
        }
    }

    // --- CAMBIAR ROL ---
    if ($action === 'change_role') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $newRole = (string)($_POST['new_role'] ?? '');
        // No permitir cambiar el rol del usuario logueado
        if ($uid === (int)$_SESSION['user_id']) {
            $mensaje = "No podés cambiar tu propio rol.";
            $msg_type = 'error';
        } elseif (!isset(ROLES[$newRole])) {
            $mensaje = "Rol inválido.";
            $msg_type = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT username, rol FROM usuarios WHERE id = ?");
            $stmt->execute([$uid]);
            $objetivo = $stmt->fetch();
            if (!$objetivo) {
                $mensaje = "No se encontró el usuario.";
                $msg_type = 'error';
            } elseif ($objetivo['rol'] === $newRole) {
                $mensaje = "El usuario ya tenía ese rol.";
            } else {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare("UPDATE usuarios SET rol = ? WHERE id = ?")->execute([$newRole, $uid]);
                    auditar($pdo, 'cambiar_rol', 'usuario', $uid,
                        ['username' => $objetivo['username'], 'rol' => $objetivo['rol']],
                        ['username' => $objetivo['username'], 'rol' => $newRole]);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                $mensaje = "Rol actualizado correctamente.";
            }
        }
    }

    // --- CAMBIAR CONTRASEÑA ---
    if ($action === 'change_password') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $newPass = (string)($_POST['new_password'] ?? '');
        $stmt = $pdo->prepare("SELECT username FROM usuarios WHERE id = ?");
        $stmt->execute([$uid]);
        $objetivo = $stmt->fetch();

        if (!$objetivo) {
            $mensaje = "No se encontró el usuario.";
            $msg_type = 'error';
        } elseif (($errPass = validar_password($newPass, $objetivo['username'])) !== null) {
            $mensaje = $errPass;
            $msg_type = 'error';
        } else {
            $hashed = password_hash($newPass, PASSWORD_DEFAULT);
            // Si la resetea un admin para otra persona, esa persona elige la suya en el próximo ingreso
            $forzar = $schema_ok && $uid !== (int)$_SESSION['user_id'];
            $pdo->beginTransaction();
            try {
                if ($forzar) {
                    $pdo->prepare("UPDATE usuarios SET password = ?, debe_cambiar_password = 1 WHERE id = ?")->execute([$hashed, $uid]);
                } else {
                    $pdo->prepare("UPDATE usuarios SET password = ? WHERE id = ?")->execute([$hashed, $uid]);
                }
                // Solo se registra el hecho: nunca la contraseña ni su hash
                auditar($pdo, $forzar ? 'resetear_password' : 'cambiar_password', 'usuario', $uid, null,
                    ['username' => $objetivo['username'], 'debe_cambiar_password' => $forzar]);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $mensaje = "Contraseña actualizada correctamente.";
        }
    }

    // --- ELIMINAR USUARIO ---
    if ($action === 'delete') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$_SESSION['user_id']) {
            $mensaje = "No podés eliminar tu propia cuenta.";
            $msg_type = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT username, rol FROM usuarios WHERE id = ?");
            $stmt->execute([$uid]);
            $objetivo = $stmt->fetch();
            if (!$objetivo) {
                $mensaje = "No se encontró el usuario.";
                $msg_type = 'error';
            } else {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$uid]);
                    auditar($pdo, 'eliminar_usuario', 'usuario', $uid, ['username' => $objetivo['username'], 'rol' => $objetivo['rol']], null);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                $mensaje = "Usuario eliminado.";
            }
        }
    }

    if ($mensaje !== '') {
        flash_set($mensaje, $msg_type);
    }
    header('Location: crear_usuario.php');
    exit;
}

$flash = flash_get();

// Obtener usuarios
// clave_antigua: la contraseña está guardada con un formato viejo (MD5) que ya no permite ingresar.
// Nunca se trae el hash a la pantalla: la base solo dice si tiene el formato moderno (empieza con "$").
$users = $pdo->query("SELECT id, username, rol, (password NOT LIKE '$%') AS clave_antigua FROM usuarios ORDER BY username ASC")->fetchAll();

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestión de Usuarios - SGO</title>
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
            <!-- Encabezado -->
            <div class="imp-page-head">
                <span class="imp-kicker">Administración</span>
                <h1>Gestión de usuarios</h1>
                <p>Crear, editar y administrar cuentas del sistema.</p>
            </div>

            <!-- Formulario de creación -->
            <form method="POST" class="imp-section">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <span class="imp-label">Nuevo usuario</span>
                <div class="imp-row">
                    <div class="field" style="flex:1 1 220px;">
                        <label for="username">Nombre de usuario</label>
                        <input type="text" id="username" name="username" required placeholder="ej. supervisor_zona1" class="input on-light"
                               pattern="[A-Za-z0-9._\-]{3,30}" minlength="3" maxlength="30" autocomplete="off"
                               title="3 a 30 caracteres: letras, números, punto, guion o guion bajo">
                    </div>
                    <div class="field" style="flex:1 1 220px;">
                        <label for="password">Contraseña inicial</label>
                        <input type="password" id="password" name="password" required placeholder="Mínimo 10 caracteres" class="input on-light"
                               minlength="10" maxlength="72" autocomplete="new-password">
                    </div>
                    <div class="field" style="flex:1 1 180px;">
                        <label for="rol">Rol</label>
                        <select name="rol" id="rol" required class="input on-light">
                            <?php foreach (ROLES as $val => $lbl): ?>
                                <option value="<?= $val ?>" <?= $val === 'supervisor' ? 'selected' : '' ?>><?= $lbl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary" style="min-height:44px;">
                        <i data-lucide="user-plus" style="width:16px; height:16px;"></i> Crear
                    </button>
                </div>
            </form>

            <!-- Usuarios existentes -->
            <div class="imp-h3" style="margin-top:0;">
                <h3>Usuarios</h3><small><?= count($users) ?> registrados</small>
            </div>

            <div class="imp-users">
                <?php foreach($users as $u):
                    $isSelf = ($u['id'] === (int)$_SESSION['user_id']);
                    $isAdmin = ($u['rol'] === 'admin');
                    $tagRol = ['admin' => 'tag-accent', 'supervisor' => 'tag-accent-2', 'consulta' => 'tag-neutral'][$u['rol']] ?? 'tag-neutral';
                ?>
                <div class="imp-user-card">
                    <div class="imp-user-top">
                        <div class="imp-avatar imp-avatar-lg <?= $isAdmin ? '' : 'accent' ?>"><?= e(strtoupper(substr($u['username'], 0, 2))) ?></div>
                        <div class="imp-user-id">
                            <strong><?= e($u['username']) ?></strong>
                            <span class="tag <?= $tagRol ?>"><?= e(ROLES[$u['rol']] ?? $u['rol']) ?></span>
                        </div>
                        <?php if($isSelf): ?><span class="tag tag-neutral">Tú</span><?php endif; ?>
                    </div>
                    <?php if (!empty($u['clave_antigua'])): ?>
                        <p class="imp-user-aviso" role="status">Esta cuenta tiene una contraseña en formato antiguo y no puede ingresar. Asignale una nueva con el botón «Contraseña».</p>
                    <?php endif; ?>

                    <div class="imp-user-actions">
                        <!-- Cambiar rol -->
                        <form method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="change_role">
                            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                            <select name="new_role" class="input on-light imp-role-select" aria-label="Cambiar rol" data-autosubmit
                                    <?= $isSelf ? 'disabled title="No podés cambiar tu propio rol"' : '' ?>>
                                <?php foreach (ROLES as $val => $lbl): ?>
                                    <option value="<?= $val ?>" <?= $val === $u['rol'] ? 'selected' : '' ?>><?= $lbl ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>

                        <!-- Cambiar contraseña -->
                        <button type="button" class="btn btn-secondary imp-mini" data-toggle-modal="passModal_<?= (int)$u['id'] ?>">
                            <i data-lucide="key" style="width:14px; height:14px;"></i> Contraseña
                        </button>

                        <!-- Eliminar -->
                        <?php if(!$isSelf): ?>
                        <form method="POST" data-confirm="<?= e('¿Eliminar al usuario ' . $u['username'] . '?') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                            <button type="submit" class="btn imp-mini imp-mini-danger" title="Eliminar usuario">
                                <i data-lucide="trash-2" style="width:14px; height:14px;"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>

                    <!-- Cambiar contraseña (inline) -->
                    <form method="POST" class="imp-passform" id="passModal_<?= $u['id'] ?>" hidden>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="change_password">
                        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                        <input type="password" name="new_password" class="input on-light" placeholder="Nueva contraseña (mín. 10)" minlength="10" maxlength="72" autocomplete="new-password" required>
                        <button type="submit" class="btn btn-primary imp-mini">
                            <i data-lucide="check" style="width:14px; height:14px;"></i> Guardar
                        </button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </main>

</body>
</html>
