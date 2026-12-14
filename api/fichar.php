<?php

declare(strict_types=1);

// Recibe una marca desde la tablet. Es idempotente por uuid: si la tablet reintenta (por ejemplo, después de un corte
// de internet) la marca no se duplica. Las reglas están en includes/asistencia_kiosco.php.
require __DIR__ . '/_inicio.php';

api_exigir_metodo('POST');

const API_CUERPO_MAX = 4096;   // una marca pesa ~250 bytes: nada razonable llega a esto

api_correr(static function (PDO $pdo, array $dispositivo): void {
    $cuerpo = (string)stream_get_contents(fopen('php://input', 'r'), API_CUERPO_MAX + 1);
    if (strlen($cuerpo) > API_CUERPO_MAX) {
        api_responder(413, ['ok' => false, 'error' => 'demasiado_grande']);
    }
    [$estado, $respuesta] = asis_recibir_marca($pdo, $dispositivo, json_decode($cuerpo, true), microtime(true));
    api_responder($estado, $respuesta);
});
