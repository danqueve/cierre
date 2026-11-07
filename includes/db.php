<?php
// Buffer de salida: evita problemas de BOM en cualquier archivo PHP
ob_start();

// Iniciar sesión antes de cualquier output
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    throw new \PDOException($e->getMessage(), (int)$e->getCode());
}

// ═══════════════════════════════════════════════════════
//  HELPERS DE SEGURIDAD
// ═══════════════════════════════════════════════════════

/**
 * Escapa salida HTML para prevenir XSS.
 */
function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
 * Lanza una excepción si es inválido.
 */
function csrf_verify(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die('<h2>Error de seguridad: token CSRF inválido. Volvé atrás y reintentá.</h2>');
    }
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
//  ROLES Y ACCESO
// ═══════════════════════════════════════════════════════
const ROLES = [
    'admin'      => 'Administrador',
    'supervisor' => 'Supervisor',
    'consulta'   => 'Solo liquidaciones',
];

/** Usuario de consulta: solo ve las liquidaciones de los cobradores. */
function es_consulta(): bool {
    return ($_SESSION['role'] ?? '') === 'consulta';
}

/** Página a la que va cada rol al entrar. */
function pagina_inicio(): string {
    return es_consulta() ? 'historial.php' : 'dashboard.php';
}

// Los usuarios de consulta solo pueden abrir estas páginas; el resto los devuelve al historial.
if (es_consulta() && !in_array(basename($_SERVER['PHP_SELF'] ?? ''), ['historial.php', 'ver_cierre.php', 'index.php', 'logout.php'], true)) {
    header('Location: historial.php');
    exit;
}
