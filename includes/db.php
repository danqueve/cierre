<?php
// Buffer de salida: evita problemas de BOM en cualquier archivo PHP
ob_start();

// ═══════════════════════════════════════════════════════
//  CARGA DE CONFIGURACIÓN DESDE .env
// ═══════════════════════════════════════════════════════
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            [$key, $value] = explode('=', $line, 2);
            $_ENV[trim($key)] = trim($value);
        }
    }
}

// ═══════════════════════════════════════════════════════
//  ERRORES Y ZONA HORARIA
// ═══════════════════════════════════════════════════════
// Los errores de PHP van al log y nunca a la pantalla, salvo APP_DEBUG=1 en el .env (solo desarrollo).
error_reporting(E_ALL);
ini_set('display_errors', (($_ENV['APP_DEBUG'] ?? '0') === '1') ? '1' : '0');
ini_set('log_errors', '1');

date_default_timezone_set('America/Argentina/Buenos_Aires');

// ═══════════════════════════════════════════════════════
//  SESIÓN (cookie endurecida, vencimiento por inactividad)
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/calculos.php';     // fórmulas de negocio (funciones puras)
require_once __DIR__ . '/validacion.php';   // validación de formularios (funciones puras)
require_once __DIR__ . '/assets.php';       // asset(): URL de CSS/JS con su fecha, para que el navegador no use versiones viejas
enviar_hsts();
sesion_iniciar();

// ═══════════════════════════════════════════════════════
//  CONEXIÓN A LA BASE
// ═══════════════════════════════════════════════════════
$host    = $_ENV['DB_HOST']    ?? 'localhost';
$db      = $_ENV['DB_NAME']    ?? 'c2881399_cierres';
$user    = $_ENV['DB_USER']    ?? 'c2881399_cierres';
$pass    = $_ENV['DB_PASS']    ?? '';
$charset = $_ENV['DB_CHARSET'] ?? 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    // Argentina no tiene horario de verano: UTC-3 todo el año
    // (desde PHP 8.4 la constante se llama Pdo\Mysql::ATTR_INIT_COMMAND y la vieja queda obsoleta en 8.5)
    (defined('Pdo\Mysql::ATTR_INIT_COMMAND') ? constant('Pdo\Mysql::ATTR_INIT_COMMAND') : PDO::MYSQL_ATTR_INIT_COMMAND) => "SET time_zone = '-03:00'",
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
} catch (\PDOException $e) {
    // El detalle (usuario, servidor) va al log; el visitante solo ve un mensaje genérico
    error_log('[cierres] No se pudo conectar a la base de datos: ' . $e->getMessage());
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Servicio no disponible</title></head>'
       . '<body style="font-family:sans-serif;padding:3rem"><h1>Servicio no disponible</h1>'
       . '<p>No pudimos conectar con la base de datos. Probá de nuevo en unos minutos o avisale al administrador.</p></body></html>';
    exit;
}
unset($pass);

// ═══════════════════════════════════════════════════════
//  VERSIÓN DEL ESQUEMA (migraciones en db/migraciones/)
// ═══════════════════════════════════════════════════════
/** Última migración que necesita este código. Si la base va atrás, el admin ve un aviso. */
const ESQUEMA_REQUERIDO = 7;

require_once __DIR__ . '/esquema.php';

/**
 * Corta la página con un aviso claro si la base todavía no tiene la migración que esa página necesita
 * (por ejemplo, subieron el código antes de correr las migraciones).
 */
function exigir_esquema(PDO $pdo, int $version): void {
    if (esquema_version($pdo) >= $version) {
        return;
    }
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Falta actualizar la base</title></head>'
       . '<body style="font-family:sans-serif;padding:3rem;max-width:40rem"><h1>Falta actualizar la base de datos</h1>'
       . '<p>Esta pantalla necesita la migración ' . str_pad((string)$version, 3, '0', STR_PAD_LEFT) . ' de la base (versión actual: '
       . str_pad((string)esquema_version($pdo), 3, '0', STR_PAD_LEFT) . ').</p>'
       . '<p>Pedile a un administrador que corra los archivos de <strong>db/migraciones</strong> en orden.</p></body></html>';
    exit;
}

// sql_tipo() vive en esquema.php (lo cargan también las pruebas, que no incluyen este archivo).

require_once __DIR__ . '/auditoria.php';   // registro de auditoría (usa esquema_version)
require_once __DIR__ . '/catalogos.php';   // zonas y empleados (usa esquema_version)
require_once __DIR__ . '/semanas.php';     // bloqueo y cierre semanal (migración 006)
require_once __DIR__ . '/rendiciones.php'; // registro y conciliación (migración 007)
require_once __DIR__ . '/reportes.php';    // reportes mensuales con los dos criterios (funciones puras)
require_once __DIR__ . '/exportar.php';    // exportación a CSV para Excel (funciones puras)
require_once __DIR__ . '/reportes_bd.php'; // lectura de los datos de los reportes

// ═══════════════════════════════════════════════════════
//  HELPERS DE SEGURIDAD
// ═══════════════════════════════════════════════════════

/**
 * Escapa salida HTML (texto y atributos) para prevenir XSS. Acepta NULL.
 */
function e($str): string {
    return htmlspecialchars((string)($str ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Valor seguro para incrustar dentro de un <script> (JSON con <, >, &, ' y " escapados).
 * Preferir atributos data-* con e(): esto es solo para los casos que necesitan un objeto JS.
 */
function js($valor): string {
    return json_encode($valor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Genera (o recupera) el token CSRF de la sesión actual.
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Devuelve el campo hidden HTML con el token CSRF.
 */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

/**
 * Valida el token CSRF enviado en el POST.
 * Corta la ejecución con 403 si es inválido.
 */
function csrf_verify(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die('<h2>Error de seguridad: token CSRF inválido. Volvé atrás y reintentá.</h2>');
    }
}

/**
 * Token de un solo uso para formularios: evita que el mismo envío se procese dos veces
 * (doble clic, botón "atrás" y reenviar, F5).
 */
function form_token(): string {
    $tokens = $_SESSION['form_tokens'] ?? [];
    $limite = time() - 7200;
    $tokens = array_filter($tokens, fn($t) => $t > $limite);
    if (count($tokens) >= 20) {
        asort($tokens);
        $tokens = array_slice($tokens, -19, null, true);
    }
    $t = bin2hex(random_bytes(16));
    $tokens[$t] = time();
    $_SESSION['form_tokens'] = $tokens;
    return '<input type="hidden" name="form_token" value="' . $t . '">';
}

/** Consume el token del formulario: true la primera vez, false si ya se usó o no existe. */
function form_token_consumir(): bool {
    $t = $_POST['form_token'] ?? '';
    if (!is_string($t) || $t === '' || !isset($_SESSION['form_tokens'][$t])) {
        return false;
    }
    unset($_SESSION['form_tokens'][$t]);
    return true;
}

// ═══════════════════════════════════════════════════════
//  MENSAJES (toasts)
// ═══════════════════════════════════════════════════════

/** Deja un mensaje para mostrarlo en la próxima pantalla (patrón Post/Redirect/Get). */
function flash_set(string $mensaje, string $tipo = 'success'): void {
    $_SESSION['flash'] = ['m' => $mensaje, 't' => $tipo];
}

/** Lee y borra el mensaje pendiente: ['m' => texto, 't' => tipo] o null. */
function flash_get(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($f) ? $f : null;
}

/**
 * Contenedor de toasts. Si hay mensaje, main.js lo muestra al cargar la página
 * (viaja como atributo data-*, escapado: nunca se interpreta como HTML ni como JS).
 */
function toast_container(?string $mensaje = null, string $tipo = 'success'): string {
    $attrs = '';
    if ($mensaje !== null && $mensaje !== '') {
        $attrs = ' data-toast="' . e($mensaje) . '" data-toast-type="' . e($tipo) . '"';
    }
    return '<div id="toast-container" class="toast-container"' . $attrs . '></div>';
}

// ═══════════════════════════════════════════════════════
//  HELPER DE FORMATO
// ═══════════════════════════════════════════════════════
function formatCurrency($val): string {
    $valor = $val ?? 0;
    return '$ ' . number_format((float)$valor, 0, ',', '.');
}
/**
 * Monto corto para gráficos y calendarios: "$ 324 mil" / "$ 1,24 M".
 */
function montoCorto($v): string {
    $v = (float)$v;
    // Desde 999.500 se muestra en millones, para no caer en "$ 1.000 mil"
    if ($v >= 999500) return '$ ' . number_format($v / 1000000, 2, ',', '.') . ' M';
    if ($v >= 1000)    return '$ ' . number_format($v / 1000, 0, ',', '.') . ' mil';
    return '$ ' . number_format($v, 0, ',', '.');
}

/**
 * Minutos -> "7h 30m" (o "8h" si no hay minutos sueltos).
 */
function formatHoras(int $min): string {
    $h = intdiv($min, 60);
    $m = $min % 60;
    return $h . 'h' . ($m > 0 ? ' ' . $m . 'm' : '');
}

// ═══════════════════════════════════════════════════════
//  CONTROL DE ACCESO POR PEDIDO
// ═══════════════════════════════════════════════════════
// Revalida al usuario contra la base (rol vigente, usuario existente) y aplica la guarda de roles.
sesion_validar_usuario($pdo);
aplicar_guarda_rol();
