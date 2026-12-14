<?php
/**
 * Entorno (.env), errores, zona horaria y conexión a la base.
 *
 * Lo cargan includes/db.php (las pantallas, con sesión y control de roles) y la API de la tablet de asistencia
 * (api/, sin sesión: se autentica con el token de la tablet). Por eso no abre sesión ni dibuja nada.
 */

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
//  CONEXIÓN A LA BASE
// ═══════════════════════════════════════════════════════

/**
 * Abre la conexión a la base con los datos del .env (zona horaria de Argentina y modo SQL estricto).
 * Si no puede conectar, deja el detalle en el log y corta con un aviso genérico: nunca muestra usuario ni servidor.
 */
function conexion_abrir(): PDO
{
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
        return $pdo;
    } catch (\PDOException $e) {
        // El detalle (usuario, servidor) va al log; el visitante solo ve un mensaje genérico
        error_log('[cierres] No se pudo conectar a la base de datos: ' . $e->getMessage());
        http_response_code(500);
        echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Servicio no disponible</title></head>'
           . '<body style="font-family:sans-serif;padding:3rem"><h1>Servicio no disponible</h1>'
           . '<p>No pudimos conectar con la base de datos. Probá de nuevo en unos minutos o avisale al administrador.</p></body></html>';
        exit;
    }
}
