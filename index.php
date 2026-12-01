<?php
require __DIR__ . '/includes/db.php';

// Si ya está logueado, redirigir a su página de inicio
if (!empty($_SESSION['user_id'])) {
    header("Location: " . pagina_inicio());
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $clave    = mb_strtolower(mb_substr($username, 0, 50));   // con esto se cuentan los intentos fallidos

    if (login_bloqueado($pdo, $clave)) {
        $error = 'Demasiados intentos fallidos. Esperá ' . LOGIN_VENTANA_MIN . ' minutos y probá de nuevo.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        $authenticated = false;
        $rehash = false;
        if ($user && !empty(password_get_info((string)$user['password'])['algo'])) {
            if (password_verify($password, $user['password'])) {
                $authenticated = true;
                $rehash = password_needs_rehash($user['password'], PASSWORD_DEFAULT);
            }
        } else {
            // Usuario inexistente, o cuenta con un hash heredado que ya no se acepta (MD5, que se filtró con el
            // historial viejo del repositorio): un administrador tiene que resetearle la contraseña desde Usuarios.
            // Se gasta el mismo tiempo en todos los casos para no revelar qué usuarios existen.
            password_hash($password, PASSWORD_DEFAULT);
        }

        if ($authenticated) {
            if ($rehash) {
                $pdo->prepare("UPDATE usuarios SET password = ? WHERE id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            if (esquema_version($pdo) >= 1) {
                $pdo->prepare("UPDATE usuarios SET ultimo_login = NOW() WHERE id = ?")->execute([$user['id']]);
            }
            login_registrar($pdo, $clave, true);
            login_exitoso($user);
            auditar_evento($pdo, 'login_ok', (int)$user['id']);
            header("Location: " . pagina_inicio());
            exit;
        }

        login_registrar($pdo, $clave, false);
        if (login_bloqueado($pdo, $clave)) {
            // Este fue el intento que superó el límite: se deja constancia una sola vez por bloqueo
            auditar_evento($pdo, 'login_bloqueo', $user ? (int)$user['id'] : null, ['usuario_intentado' => $clave, 'minutos' => LOGIN_VENTANA_MIN]);
        }
        usleep(random_int(150000, 350000));
        $error = "Credenciales incorrectas";
    }
}

// Mensaje para mostrar: el error del intento o un aviso pendiente (por ejemplo, sesión vencida)
$aviso = $error !== '' ? ['m' => $error, 't' => 'error'] : flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Imperio Cierres</title>
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
    <main class="imp-login">
        <div class="imp-login-card">
            <div class="imp-brand-logo imp-login-logo"><img src="assets/img/logo.png" alt="Imperio"></div>
            <div class="imp-login-head">
                <span class="imp-kicker">Sistema de gestión</span>
                <h1>Bienvenido<span class="dot">.</span></h1>
                <p>Ingresá con tu usuario para cargar y revisar los cierres.</p>
            </div>

            <?= toast_container($aviso['m'] ?? null, $aviso['t'] ?? 'success') ?>

            <form method="POST" class="imp-login-form">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="username">Usuario</label>
                    <input type="text" id="username" name="username" class="input on-light" placeholder="Ingresá tu usuario" required autocomplete="username" maxlength="50">
                </div>
                <div class="field">
                    <label for="password">Contraseña</label>
                    <input type="password" id="password" name="password" class="input on-light" placeholder="••••••••" required autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-primary imp-login-btn">Iniciar sesión</button>
            </form>

            <div class="imp-login-foot">&copy; <?= date('Y') ?> Gestión Imperio</div>
        </div>
    </main>
</body>
</html>
