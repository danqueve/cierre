<?php

declare(strict_types=1);

// Las pruebas cargan solo lo puro. includes/db.php (sesión, PDO, cabeceras) no se incluye nunca.
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/calculos.php';
require_once __DIR__ . '/../includes/validacion.php';
require_once __DIR__ . '/../includes/assets.php';
require_once __DIR__ . '/../includes/auth.php';   // matriz de permisos (la usan rendiciones.php y las pantallas)
require_once __DIR__ . '/../includes/esquema.php';
require_once __DIR__ . '/../includes/auditoria.php';
require_once __DIR__ . '/../includes/consolidar.php';
require_once __DIR__ . '/../includes/semanas.php';
require_once __DIR__ . '/../includes/rendiciones.php';
require_once __DIR__ . '/../includes/asistencia.php';
require_once __DIR__ . '/../includes/asistencia_bd.php';
require_once __DIR__ . '/../includes/asistencia_kiosco.php';
require_once __DIR__ . '/../includes/catalogos.php';
require_once __DIR__ . '/../includes/reportes.php';
require_once __DIR__ . '/../includes/exportar.php';
require_once __DIR__ . '/../includes/reportes_bd.php';
require_once __DIR__ . '/../includes/respaldo.php';
require_once __DIR__ . '/Db/ConexionDb.php';   // trait común de los tests que usan la base local
