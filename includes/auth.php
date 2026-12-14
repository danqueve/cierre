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

/**
 * Matriz de permisos: acción => roles que pueden hacerla. Es la única fuente de verdad de "quién puede qué":
 * las páginas, el menú y los botones preguntan con puede() / requiere_permiso(), nunca comparan roles a mano.
 *
 *  - consulta:   solo ve las liquidaciones de los cobradores.
 *  - supervisor: carga cobranzas y jornales, registra rendiciones y mira reportes.
 *  - admin:      todo lo anterior, más conciliar, anular, cerrar y reabrir semanas, catálogos, usuarios y auditoría.
 */
const PERMISOS = [
    'liquidaciones.ver'     => ['admin', 'supervisor', 'consulta'],   // historial de cobranzas y liquidación de cada cierre
    'jornales.ver'          => ['admin', 'supervisor'],               // historial de horas y recibos de jornales
    'cargar'                => ['admin', 'supervisor'],               // cargar y editar cobranzas y jornales (semana abierta)
    'reportes.ver'          => ['admin', 'supervisor'],               // dashboard, reportes, exportaciones y hojas impresas
    'rendiciones.registrar' => ['admin', 'supervisor'],               // registrar lo que rindió cada cobrador
    'rendiciones.conciliar' => ['admin'],                             // conciliar o modificar una rendición conciliada
    'cierres.anular'        => ['admin'],                             // anular y restaurar cierres
    'semanas.gestionar'     => ['admin'],                             // cerrar y reabrir semanas
    'catalogos.gestionar'   => ['admin'],                             // zonas y empleados
    'usuarios.gestionar'    => ['admin'],                             // altas, roles, contraseñas y bajas
    'auditoria.ver'         => ['admin'],                             // registro de cambios
    'datos.revisar'         => ['admin'],                             // revisión y consolidación de datos
    'sistema.avisos'        => ['admin'],                             // avisos técnicos (por ejemplo, base de datos desactualizada)
    'asistencia.ver'        => ['admin', 'supervisor'],               // quién fichó hoy y las marcas de cada semana
    'asistencia.gestionar'  => ['admin'],                             // corregir marcas, horario y tablets
];

/**
 * Permiso que exige cada pantalla. Una pantalla que no figura acá (ni en PAGINAS_LIBRES) no se puede abrir:
 * si se agrega una página nueva hay que declararla, y una prueba lo verifica.
 */
const PERMISO_PAGINA = [
    'historial.php'             => 'liquidaciones.ver',
    'ver_cierre.php'            => 'liquidaciones.ver',
    'historial_horas.php'       => 'jornales.ver',
    'liquidar_horas.php'        => 'jornales.ver',
    'cargar.php'                => 'cargar',
    'cargar_horas.php'          => 'cargar',
    'dashboard.php'             => 'reportes.ver',
    'reportes_mensuales.php'    => 'reportes.ver',
    'reportes_jornales.php'     => 'reportes.ver',
    'ver_impresion_reporte.php' => 'reportes.ver',
    'exportar.php'              => 'reportes.ver',
    'rendiciones.php'           => 'rendiciones.registrar',
    'anular_cierre.php'         => 'cierres.anular',
    'eliminar_cierre.php'       => 'cierres.anular',
    'restaurar_cierre.php'      => 'cierres.anular',
    'semanas.php'               => 'semanas.gestionar',
    'catalogos.php'             => 'catalogos.gestionar',
    'crear_usuario.php'         => 'usuarios.gestionar',
    'registro_cambios.php'      => 'auditoria.ver',
    'revision_datos.php'        => 'datos.revisar',
    'asistencia.php'            => 'asistencia.ver',
    'fichajes.php'              => 'asistencia.ver',
    'asistencia_ajustes.php'    => 'asistencia.gestionar',
];

/** Pantallas abiertas a cualquier usuario (el ingreso, la salida y el cambio de la propia contraseña). */
const PAGINAS_LIBRES = ['index.php', 'logout.php', 'cambiar_password.php'];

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

/**
 * HSTS: le dice al navegador que use siempre HTTPS con este sitio. Solo se envía si la conexión ya es HTTPS
 * (en HTTP no tiene efecto, y en desarrollo local no corresponde). Seis meses, sin includeSubDomains ni preload.
 */
function enviar_hsts(): void {
    if (es_https() && !headers_sent()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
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

/** Página a la que va cada usuario al entrar. */
function pagina_inicio(): string {
    if (!empty($_SESSION['debe_cambiar_password'])) {
        return 'cambiar_password.php';
    }
    // Quien puede ver reportes arranca en el dashboard; quien solo ve liquidaciones, en el historial
    return puede('reportes.ver') ? 'dashboard.php' : 'historial.php';
}

/** Exige un usuario con sesión iniciada. */
function requiere_login(): void {
    if (empty($_SESSION['user_id'])) {
        header('Location: index.php');
        exit;
    }
}

/** ¿Este rol puede hacer esta acción? Pura (no mira la sesión). Una acción desconocida nunca se permite. */
function rol_puede(string $rol, string $accion): bool {
    return in_array($rol, PERMISOS[$accion] ?? [], true);
}

/** ¿El usuario con sesión puede hacer esta acción? Sin sesión, nunca. */
function puede(string $accion): bool {
    return !empty($_SESSION['user_id']) && rol_puede((string)($_SESSION['role'] ?? ''), $accion);
}

/** Qué hace el sistema con alguien que pidió algo que no le corresponde: lo manda a su pantalla de inicio con un aviso. */
function denegar_acceso(): void {
    $destino = pagina_inicio();
    if ($destino === pagina_actual()) {
        // Ni su propia pantalla de inicio le corresponde (rol inválido): se corta, sin redirigir en círculos
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Sin acceso</title></head>'
           . '<body style="font-family:sans-serif;padding:3rem"><h1>Sin acceso</h1>'
           . '<p>Tu usuario no tiene permiso para usar esta pantalla. Avisale al administrador.</p></body></html>';
        exit;
    }
    // Un envío de formulario denegado (por ejemplo, con una pestaña vieja después de que le cambiaron el rol) aclara que no se guardó nada
    $esLectura = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
    flash_set($esLectura ? 'No tenés permiso para abrir esa pantalla.' : 'No tenés permiso para hacer esa acción. No se guardó nada.', 'error');
    header('Location: ' . $destino);
    exit;
}

/** Exige sesión iniciada y permiso para la acción indicada (ver PERMISOS). */
function requiere_permiso(string $accion): void {
    requiere_login();
    if (!puede($accion)) {
        denegar_acceso();
    }
}

/**
 * Guarda por pedido (la corre db.php), antes de que cada página haga sus propias comprobaciones:
 *  - quien debe cambiar la contraseña solo puede abrir esa pantalla o salir;
 *  - cada pantalla exige el permiso que le asigna PERMISO_PAGINA; la que no figura se niega.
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
    if (in_array($pagina, PAGINAS_LIBRES, true)) {
        return;
    }
    $accion = PERMISO_PAGINA[$pagina] ?? null;
    if ($accion === null || !puede($accion)) {
        denegar_acceso();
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
