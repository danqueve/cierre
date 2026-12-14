<?php

declare(strict_types=1);

// La tablet consulta esto cada minuto: hora del servidor, horario, empleados con PIN y las marcas de hoy.
// Con esa copia la tablet puede seguir fichando aunque se corte internet.
require __DIR__ . '/_inicio.php';

api_exigir_metodo('GET');
api_correr(static function (PDO $pdo, array $dispositivo): void {
    api_responder(200, asis_estado_tablet($pdo, $dispositivo, microtime(true)));
});
