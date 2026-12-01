<?php
/**
 * Respaldo y verificación de la base de datos. Solo se ejecuta por línea de comandos.
 *
 *   Respaldar:
 *     php scripts/respaldar_base.php --destino=/ruta/fuera/del/sitio [--conservar=14] [--sin-triggers]
 *
 *   Verificar una restauración (compara las filas de cada tabla con las que tenía el respaldo):
 *     php scripts/respaldar_base.php --verificar=/ruta/cierres_AAAAMMDD_HHMMSS.sql.gz --base=nombre_de_la_base_restaurada
 *
 * Lee la conexión del .env, igual que el sistema. No usa mysqldump ni exec(): alcanza con PHP y PDO, que es lo que
 * suele haber en un hosting compartido. El respaldo es un archivo SQL comprimido (.sql.gz) que se restaura con
 * phpMyAdmin → Importar o con `mysql --default-character-set=utf8mb4`, siempre en una base NUEVA y vacía.
 *
 * La carpeta de destino tiene que estar FUERA de la carpeta del sitio: el respaldo contiene todos los datos.
 * Ver docs/RESPALDOS.md.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// La misma zona horaria que el sistema (includes/db.php): los nombres y la hora del respaldo salen en hora argentina
date_default_timezone_set('America/Argentina/Buenos_Aires');

require_once __DIR__ . '/../includes/respaldo.php';

const PATRON_ARCHIVO = '/^cierres_\d{8}_\d{6}\.sql\.gz$/';

/** @return never */
function salir_con_error(string $mensaje, int $codigo = 1): void
{
    fwrite(STDERR, "ERROR: $mensaje\n");
    exit($codigo);
}

/** Lee el .env del sitio (misma lógica que includes/db.php). */
function leer_env(): array
{
    $ruta = dirname(__DIR__) . '/.env';
    if (!is_file($ruta)) {
        salir_con_error('No se encuentra el archivo .env del sitio.');
    }
    $env = [];
    foreach (file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
        if (strpos(trim($linea), '#') === 0 || strpos($linea, '=') === false) {
            continue;
        }
        [$clave, $valor] = explode('=', $linea, 2);
        $env[trim($clave)] = trim($valor);
    }
    return $env;
}

function conectar(array $env, ?string $base = null): PDO
{
    $base = $base ?? ($env['DB_NAME'] ?? '');
    $dsn = 'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ';dbname=' . $base . ';charset=' . ($env['DB_CHARSET'] ?? 'utf8mb4');
    try {
        return new PDO($dsn, $env['DB_USER'] ?? '', $env['DB_PASS'] ?? '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        // El mensaje de PDO puede incluir el usuario o el servidor: se informa solo lo necesario
        salir_con_error('No se pudo conectar a la base "' . $base . '". Revisá el .env y que el servidor esté activo.');
    }
}

function opcion(array $argv, string $nombre): ?string
{
    foreach ($argv as $arg) {
        if (strpos($arg, "--$nombre=") === 0) {
            return substr($arg, strlen($nombre) + 3);
        }
        if ($arg === "--$nombre") {
            return '1';
        }
    }
    return null;
}

/** Normaliza una ruta para compararla (barras iguales, sin barra final, minúsculas en Windows). */
function ruta_normalizada(string $ruta): string
{
    $ruta = rtrim(str_replace('\\', '/', $ruta), '/');
    return DIRECTORY_SEPARATOR === '\\' ? strtolower($ruta) : $ruta;
}

// ═══════════════════════════════════════════════════════
//  RESPALDO
// ═══════════════════════════════════════════════════════

function respaldar(array $argv): void
{
    $destino = opcion($argv, 'destino');
    if ($destino === null || $destino === '1' || $destino === '') {
        salir_con_error('Indicá la carpeta de destino: --destino=/ruta/fuera/del/sitio');
    }
    $conservar = (int)(opcion($argv, 'conservar') ?? 14);
    if ($conservar < 1) {
        salir_con_error('--conservar tiene que ser un número mayor a 0.');
    }
    $conTriggers = opcion($argv, 'sin-triggers') === null;

    $creada = false;
    if (!is_dir($destino)) {
        if (!@mkdir($destino, 0700, true)) {
            salir_con_error('No se pudo crear la carpeta de destino.');
        }
        $creada = true;
    }
    $carpeta = realpath($destino);
    $sitio = realpath(dirname(__DIR__));
    if ($carpeta === false || $sitio === false) {
        salir_con_error('No se pudo resolver la ruta de destino.');
    }
    if (strpos(ruta_normalizada($carpeta) . '/', ruta_normalizada($sitio) . '/') === 0) {
        if ($creada) {
            @rmdir($carpeta);   // no deja una carpeta nueva dentro del sitio (rmdir solo borra carpetas vacías)
        }
        salir_con_error('La carpeta de destino está dentro del sitio y se podría descargar por web. Elegí una carpeta fuera de ' . basename($sitio) . '.');
    }
    if (!is_writable($carpeta)) {
        salir_con_error('La carpeta de destino no admite escritura.');
    }

    set_time_limit(0);
    $env = leer_env();
    $pdo = conectar($env);
    $base = $env['DB_NAME'] ?? '';

    $nombre = 'cierres_' . date('Ymd_His') . '.sql.gz';
    $final = $carpeta . DIRECTORY_SEPARATOR . $nombre;
    $parcial = $final . '.parte';
    $gz = @gzopen($parcial, 'wb6');
    if ($gz === false) {
        salir_con_error('No se pudo crear el archivo de respaldo.');
    }
    @chmod($parcial, 0600);

    // Todas las tablas se leen del mismo instante: el respaldo es consistente aunque alguien esté cargando datos
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    $filas = [];
    $triggers = 0;
    try {
        respaldo_escribir($gz, "-- Respaldo de la base \"$base\" generado el " . date('Y-m-d H:i:s') . "
"
            . "-- Restaurar en una base NUEVA y vacía (phpMyAdmin → Importar, o mysql --default-character-set=utf8mb4).
"
            . "SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;
SET UNIQUE_CHECKS = 0;
"
            . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION';
");

        foreach (respaldo_listar_tablas($pdo) as $tabla) {
            $escritas = respaldo_volcar_tabla($pdo, $gz, $tabla);
            $enBase = (int)$pdo->query('SELECT COUNT(*) FROM ' . respaldo_identificador($tabla))->fetchColumn();
            if ($escritas !== $enBase) {
                throw new RuntimeException("La tabla $tabla tiene $enBase filas pero se escribieron $escritas.");
            }
            $filas[$tabla] = $escritas;
        }
        if ($conTriggers) {
            $triggers = respaldo_volcar_triggers($pdo, $gz);
        }
        $pdo->exec('COMMIT');

        respaldo_escribir($gz, "
SET FOREIGN_KEY_CHECKS = 1;
SET UNIQUE_CHECKS = 1;

-- Filas por tabla (las usa --verificar):
");
        foreach ($filas as $tabla => $n) {
            respaldo_escribir($gz, "-- @filas $tabla=$n
");
        }
        respaldo_escribir($gz, "-- @fin
");
        gzclose($gz);

        // Se comprueba que el archivo se pueda leer completo antes de darlo por bueno
        if (respaldo_leer($parcial)['filas'] !== $filas) {
            throw new RuntimeException('El archivo generado no coincide con lo que se leyó de la base.');
        }
        if (!@rename($parcial, $final)) {
            throw new RuntimeException('No se pudo guardar el archivo de respaldo.');
        }
    } catch (Throwable $e) {
        try {
            gzclose($gz);
        } catch (Throwable $yaCerrado) {
            // el archivo ya estaba cerrado: no hay nada más que hacer
        }
        @unlink($parcial);
        salir_con_error('Falló el respaldo y no se guardó nada: ' . $e->getMessage());
    }
    @chmod($final, 0600);

    echo "Respaldo guardado: $final (" . number_format((int)filesize($final), 0, ',', '.') . " bytes)\n";
    foreach ($filas as $tabla => $n) {
        echo '  ' . str_pad($tabla, 22) . str_pad((string)$n, 8, ' ', STR_PAD_LEFT) . " filas\n";
    }
    if ($triggers > 0) {
        echo "  $triggers trigger(s) incluidos\n";
    }
    $vistas = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'")->fetchAll(PDO::FETCH_NUM);
    if ($vistas) {
        echo 'AVISO: la base tiene ' . count($vistas) . " vista(s) que este respaldo NO incluye (el sistema no usa vistas).\n";
    }
    limpiar_viejos($carpeta, $conservar, $nombre);
}

/** Borra los respaldos más viejos de la carpeta (solo archivos con el nombre de este script) y deja los últimos N. */
function limpiar_viejos(string $carpeta, int $conservar, string $recienCreado): void
{
    $archivos = [];
    foreach (scandir($carpeta) ?: [] as $archivo) {
        if (preg_match(PATRON_ARCHIVO, $archivo)) {
            $archivos[] = $archivo;
        }
    }
    rsort($archivos);   // el nombre lleva la fecha: los más nuevos primero
    $borrados = 0;
    foreach (array_slice($archivos, $conservar) as $viejo) {
        if ($viejo !== $recienCreado && @unlink($carpeta . DIRECTORY_SEPARATOR . $viejo)) {
            $borrados++;
        }
    }
    echo 'Respaldos guardados en la carpeta: ' . min(count($archivos), $conservar) . " (se conservan los últimos $conservar)"
        . ($borrados ? ", se borraron $borrados más viejos" : '') . ".\n";
}

// ═══════════════════════════════════════════════════════
//  VERIFICACIÓN
// ═══════════════════════════════════════════════════════

function verificar(array $argv): void
{
    $archivo = opcion($argv, 'verificar');
    $base = opcion($argv, 'base');
    if ($archivo === null || $archivo === '1' || $base === null || $base === '1' || $base === '') {
        salir_con_error('Uso: --verificar=/ruta/respaldo.sql.gz --base=nombre_de_la_base_restaurada');
    }
    if (!is_file($archivo)) {
        salir_con_error('No existe el archivo de respaldo indicado.');
    }
    try {
        $esperado = respaldo_leer($archivo)['filas'];
    } catch (RuntimeException $e) {
        salir_con_error($e->getMessage());
    }
    $env = leer_env();
    $pdo = conectar($env, $base);

    $existentes = array_flip(respaldo_listar_tablas($pdo));
    $problemas = 0;
    echo "Verificación de $base contra " . basename($archivo) . "\n";
    foreach ($esperado as $tabla => $n) {
        if (!isset($existentes[$tabla])) {
            echo '  ' . str_pad($tabla, 22) . "FALTA la tabla\n";
            $problemas++;
            continue;
        }
        $real = (int)$pdo->query('SELECT COUNT(*) FROM ' . respaldo_identificador($tabla))->fetchColumn();
        $ok = $real === $n;
        $problemas += $ok ? 0 : 1;
        echo '  ' . str_pad($tabla, 22) . str_pad("$real / $n", 14) . ($ok ? 'ok' : 'NO COINCIDE') . "\n";
    }
    $sobrantes = array_diff(array_keys($existentes), array_keys($esperado));
    foreach ($sobrantes as $tabla) {
        echo '  ' . str_pad($tabla, 22) . "sobra (no estaba en el respaldo)\n";
        $problemas++;
    }
    echo $problemas === 0 ? "Resultado: la restauración coincide con el respaldo.\n" : "Resultado: $problemas diferencia(s). Revisá antes de confiar en este respaldo.\n";
    exit($problemas === 0 ? 0 : 1);
}

// ═══════════════════════════════════════════════════════

if (opcion($argv, 'verificar') !== null) {
    verificar($argv);
} elseif (opcion($argv, 'destino') !== null) {
    respaldar($argv);
} else {
    echo "Uso:\n"
       . "  php scripts/respaldar_base.php --destino=/ruta/fuera/del/sitio [--conservar=14] [--sin-triggers]\n"
       . "  php scripts/respaldar_base.php --verificar=/ruta/respaldo.sql.gz --base=nombre_de_la_base_restaurada\n";
    exit(2);
}
