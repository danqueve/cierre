<?php

declare(strict_types=1);

// Arranque común de la API de la tablet de fichaje. No abre sesión ni aplica los roles de Cierres: la tablet se
// identifica solo con el token de su dispositivo (cabecera X-Device-Token).
require_once __DIR__ . '/../includes/conexion.php';
require_once __DIR__ . '/../includes/calculos.php';
require_once __DIR__ . '/../includes/validacion.php';
require_once __DIR__ . '/../includes/auth.php';          // solo enviar_hsts(); la sesión no se inicia
require_once __DIR__ . '/../includes/asistencia.php';
require_once __DIR__ . '/../includes/asistencia_bd.php';
require_once __DIR__ . '/../includes/asistencia_kiosco.php';

enviar_hsts();

/** Responde en JSON y termina. Nunca deja salir el detalle de un error interno. */
function api_responder(int $estado, array $cuerpo): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($estado);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Corta con 405 si el método no es el esperado. */
function api_exigir_metodo(string $metodo): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $metodo) {
        header('Allow: ' . $metodo);
        api_responder(405, ['ok' => false, 'error' => 'metodo']);
    }
}

/**
 * Corre el endpoint. Si algo falla (base caída, esquema sin migrar, falta la sal del PIN) responde 500 sin detalles
 * y deja el motivo en el log; la tablet lo toma como "sin conexión" y reintenta más tarde.
 *
 * @param callable(PDO, array): void $endpoint recibe la conexión y el dispositivo autenticado
 */
function api_correr(callable $endpoint): void
{
    try {
        $pdo = conexion_abrir();
        $dispositivo = asis_dispositivo_autenticar($pdo, $_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '');
        if ($dispositivo === null) {
            api_responder(401, ['ok' => false, 'error' => 'dispositivo_no_autorizado']);
        }
        $endpoint($pdo, $dispositivo);
    } catch (Throwable $e) {
        error_log('[cierres] API de asistencia: ' . get_class($e) . ': ' . $e->getMessage());
        api_responder(500, ['ok' => false, 'error' => 'error_interno']);
    }
}
