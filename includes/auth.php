<?php
/**
 * Sesión, roles, contraseñas, intentos de login y control de acceso.
 *
 * Lo carga includes/db.php: las páginas siguen requiriendo solo db.php.
 * Las funciones que necesitan la base reciben el PDO por parámetro.
 */

const ROLES = [
    'admin'      => 'Administrador',
    'supervisor' => 'Supervisor',
    'consulta'   => 'Solo liquidaciones',
];

/** Páginas que puede abrir el usuario de consulta (solo ver liquidaciones de cobradores). */
const PAGINAS_CONSULTA = ['historial.php', 'ver_cierre.php', 'cambiar_password.php', 'index.php', 'logout.php'];

/** Tiempos de sesión, en segundos. */
const SESION_INACTIVIDAD = 1800;    // 30 min sin actividad
const SESION_MAXIMA      = 36000;   // 10 h desde el login

/** Límite de intentos fallidos de login dentro de la ventana. */
const LOGIN_MAX_USUARIO = 5;
const LOGIN_MAX_IP      = 20;
const LOGIN_VENTANA_MIN = 15;

// ═══════════════════════════════════════════════════════
//  SESIÓN
// ═══════════════════════════════════════════════════════

function es_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Nombre del archivo PHP que se está ejecutando (sin PATH_INFO: /cargar.php/historial.php => cargar.php). */
function pagina_actual(): string {
    return basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
}

/**
 * Inicia la sesión con cookie endurecida y aplica los límites de tiempo.
 * Si la sesión ya estaba iniciada (por ejemplo en pruebas por consola) solo aplica los límites.
 */
function sesion_iniciar(): void {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        // La cookie solo viaja a esta aplicación (carpeta donde está instalada)
        $base = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        $base = ($base === '' || $base[0] !== '/') ? '/' : rtrim($base, '/') . '/';

        session_name('imperio_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $base,
            'secure'   => es_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (empty($_SESSION['user_id'])) {
        return;
    }

    $ahora  = time();
    $inicio = (int)($_SESSION['inicio'] ?? $ahora);
    $ultimo = (int)($_SESSION['ultimo_acceso'] ?? $ahora);

    if (($ahora - $ultimo) > SESION_INACTIVIDAD || ($ahora - $inicio) > SESION_MAXIMA) {
        sesion_cerrar();
        // Sesión nueva y vacía, solo para dejar el aviso en la pantalla de login
        session_id(session_create_id());
        session_start();
        $_SESSION['flash'] = ['m' => 'Tu sesión venció por inactividad. Ingresá de nuevo.', 't' => 'info'];
        return;
    }

    $_SESSION['inicio']        = $inicio;
    $_SESSION['ultimo_acceso'] = $ahora;
}

/** Vacía y destruye la sesión, y borra su cookie. */
function sesion_cerrar(): void {
    $_SESSION = [];
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();
}

/**
 * Vuelve a leer el usuario en cada pedido: si lo eliminaron se cierra su sesión,
 * y los cambios de rol o de contraseña obligatoria rigen enseguida.
 */
function sesion_validar_usuario(PDO $pdo): void {
    if (empty($_SESSION['user_id'])) {
        return;
    }
    $st = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
    $st->execute([(int)$_SESSION['user_id']]);
    $u = $st->fetch();
    if (!$u) {
        sesion_cerrar();
        return;
    }
    $_SESSION['username']              = $u['username'];
    $_SESSION['role']                  = $u['rol'];
    $_SESSION['debe_cambiar_password'] = !empty($u['debe_cambiar_password']);
}

/** Alta de la sesión de un usuario autenticado: nuevo ID y nuevo token CSRF. */
function login_exitoso(array $user): void {
    session_regenerate_id(true);
    unset($_SESSION['csrf_token'], $_SESSION['form_tokens'], $_SESSION['flash']);
    $_SESSION['user_id']                = (int)$user['id'];
    $_SESSION['username']               = $user['username'];
    $_SESSION['role']                   = $user['rol'];
    $_SESSION['debe_cambiar_password']  = !empty($user['debe_cambiar_password']);
    $_SESSION['inicio']                 = time();
    $_SESSION['ultimo_acceso']          = time();
}

// ═══════════════════════════════════════════════════════
//  ROLES Y ACCESO
// ═══════════════════════════════════════════════════════

/** Usuario de consulta: solo ve las liquidaciones de los cobradores. */
function es_consulta(): bool {
    return ($_SESSION['role'] ?? '') === 'consulta';
}

/** Página a la que va cada usuario al entrar. */
function pagina_inicio(): string {
    if (!empty($_SESSION['debe_cambiar_password'])) {
        return 'cambiar_password.php';
    }
    return es_consulta() ? 'historial.php' : 'dashboard.php';
}

/** Exige un usuario con sesión iniciada. */
function requiere_login(): void {
    if (empty($_SESSION['user_id'])) {
        header('Location: index.php');
        exit;
    }
}

/** Exige sesión iniciada y alguno de los roles indicados. */
function requiere_rol(string ...$roles): void {
    requiere_login();
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
        header('Location: ' . pagina_inicio());
        exit;
    }
}

/**
 * Guarda por pedido (la corre db.php):
 *  - quien debe cambiar la contraseña solo puede abrir esa pantalla o salir;
 *  - el usuario de consulta solo puede abrir las páginas de PAGINAS_CONSULTA.
 */
function aplicar_guarda_rol(): void {
    if (empty($_SESSION['user_id'])) {
        return;
    }
    $pagina = pagina_actual();

    if (!empty($_SESSION['debe_cambiar_password']) && !in_array($pagina, ['cambiar_password.php', 'logout.php'], true)) {
        header('Location: cambiar_password.php');
        exit;
    }
    if (es_consulta() && !in_array($pagina, PAGINAS_CONSULTA, true)) {
        header('Location: historial.php');
        exit;
    }
}

// ═══════════════════════════════════════════════════════
//  CONTRASEÑAS
// ═══════════════════════════════════════════════════════

/** Devuelve el motivo del rechazo o null si la contraseña es aceptable. */
function validar_password(string $password, string $usuario = ''): ?string {
    if (mb_strlen($password) < 10) {
        return 'La contraseña debe tener al menos 10 caracteres.';
    }
    if (strlen($password) > 72) {
        return 'La contraseña no puede superar los 72 caracteres.';
    }
    if ($usuario !== '' && mb_strtolower($password) === mb_strtolower($usuario)) {
        return 'La contraseña no puede ser igual al usuario.';
    }
    $comunes = ['1234567890', '0123456789', '12345678910', 'contraseña', 'contrasena1', 'password12', 'passw0rd123', 'qwertyuiop'];
    if (in_array(mb_strtolower($password), $comunes, true)) {
        return 'Esa contraseña es demasiado común. Elegí otra.';
    }
    return null;
}

/** Usuario válido para crear cuentas: letras, números, punto, guion y guion bajo (3 a 30). */
function validar_username(string $username): bool {
    return (bool)preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username);
}

// ═══════════════════════════════════════════════════════
//  LÍMITE DE INTENTOS DE LOGIN (requiere la migración 001)
// ═══════════════════════════════════════════════════════

function login_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** true si el usuario o la IP superaron los fallos permitidos en la ventana. */
function login_bloqueado(PDO $pdo, string $username): bool {
    if (esquema_version($pdo) < 1) {
        return false;
    }
    $st = $pdo->prepare(
        'SELECT COALESCE(SUM(username = ?), 0) AS por_usuario, COALESCE(SUM(ip = ?), 0) AS por_ip
           FROM login_intentos
          WHERE exito = 0 AND creado_en > (NOW() - INTERVAL ' . (int)LOGIN_VENTANA_MIN . ' MINUTE)'
    );
    $st->execute([$username, login_ip()]);
    $r = $st->fetch();
    return (int)$r['por_usuario'] >= LOGIN_MAX_USUARIO || (int)$r['por_ip'] >= LOGIN_MAX_IP;
}

function login_registrar(PDO $pdo, string $username, bool $exito): void {
    if (esquema_version($pdo) < 1) {
        return;
    }
    $pdo->prepare('INSERT INTO login_intentos (username, ip, exito) VALUES (?, ?, ?)')
        ->execute([$username, login_ip(), $exito ? 1 : 0]);
    if ($exito) {
        // Un ingreso correcto borra los fallos de ese usuario
        $pdo->prepare('DELETE FROM login_intentos WHERE username = ? AND exito = 0')->execute([$username]);
    }
    // Limpieza de registros viejos (en 1 de cada 25 intentos, para no cargar cada pedido)
    if ($exito || random_int(1, 25) === 1) {
        $pdo->exec('DELETE FROM login_intentos WHERE creado_en < (NOW() - INTERVAL 30 DAY)');
    }
}
