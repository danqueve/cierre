<?php
/**
 * Respaldo de la base de datos en un archivo SQL comprimido (.sql.gz).
 *
 * Son las piezas del respaldo; scripts/respaldar_base.php es el punto de entrada por consola. Usan solo PDO:
 * no necesitan mysqldump ni exec(), que muchos hostings compartidos bloquean. Todas las fallas se informan con
 * RuntimeException.
 *
 * Qué escribe el SQL de cada tabla: estructura (SHOW CREATE TABLE) y filas, con estas reglas:
 *  - BLOB/BINARY en hexadecimal; BIT como número (PDO lo entrega como "170", no como bytes); lo demás, texto entre comillas.
 *  - Las columnas generadas (VIRTUAL/STORED) no se escriben: la base las recalcula y rechazaría un valor explícito.
 *    Las que solo tienen un DEFAULT (por ejemplo CURRENT_TIMESTAMP) sí: su valor guardado no debe perderse.
 *  - El tipo se reconoce por su nombre base: un ENUM('orbital') no es un BIT.
 */

/** Atributo "consulta sin buffer" de PDO MySQL: nombre nuevo desde PHP 8.4, el viejo queda obsoleto en 8.5. */
function respaldo_atributo_sin_buffer(): int
{
    return defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY') : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
}

/** Nombre de tabla o columna listo para usar en SQL. */
function respaldo_identificador(string $nombre): string
{
    return '`' . str_replace('`', '``', $nombre) . '`';
}

/**
 * @param resource $gz archivo abierto con gzopen
 * @throws RuntimeException si no se puede escribir (por ejemplo, falta espacio en disco)
 */
function respaldo_escribir($gz, string $texto): void
{
    if (gzwrite($gz, $texto) === false) {
        throw new RuntimeException('No se pudo escribir el archivo de respaldo (¿falta espacio en disco?).');
    }
}

/** @return string[] nombres de las tablas base de la base conectada, ordenados */
function respaldo_listar_tablas(PDO $pdo): array
{
    $tablas = [];
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $fila) {
        $tablas[] = $fila[0];
    }
    sort($tablas);
    return $tablas;
}

/**
 * ¿La columna es generada de verdad (VIRTUAL/STORED)? Se decide por la columna Extra de SHOW COLUMNS.
 * OJO: "DEFAULT_GENERATED" (MySQL 8) es una columna común con DEFAULT CURRENT_TIMESTAMP: esa SÍ se guarda.
 */
function respaldo_es_columna_generada(string $extra): bool
{
    return (bool)preg_match('/\b(VIRTUAL|STORED) GENERATED\b|\bPERSISTENT\b/i', $extra);
}

/**
 * Cómo se escribe una columna según su tipo: 'bit', 'hex' (BLOB/BINARY) o 'texto'.
 * Se reconoce por el nombre base del tipo: un ENUM('orbital') o un SET('bit') no son un BIT.
 */
function respaldo_forma_de_tipo(string $tipo): string
{
    if (preg_match('/^bit/i', $tipo)) {
        return 'bit';
    }
    return preg_match('/^(tiny|medium|long)?blob|^(var)?binary/i', $tipo) ? 'hex' : 'texto';
}

/**
 * Cómo se escribe cada columna que se vuelca ('hex', 'bit' o 'texto'). Las generadas no figuran.
 *
 * @return array<string, string> nombre de la columna => forma
 */
function respaldo_formas_de_columnas(PDO $pdo, string $tabla): array
{
    $formas = [];
    foreach ($pdo->query('SHOW COLUMNS FROM ' . respaldo_identificador($tabla))->fetchAll() as $c) {
        if (!respaldo_es_columna_generada((string)$c['Extra'])) {
            $formas[$c['Field']] = respaldo_forma_de_tipo((string)$c['Type']);
        }
    }
    return $formas;
}

/**
 * Escribe el SQL de una tabla (estructura + filas) y devuelve cuántas filas escribió.
 *
 * @param resource $gz
 */
function respaldo_volcar_tabla(PDO $pdo, $gz, string $tabla): int
{
    $t = respaldo_identificador($tabla);
    $create = $pdo->query("SHOW CREATE TABLE $t")->fetch(PDO::FETCH_NUM);
    respaldo_escribir($gz, "\n-- Tabla $tabla\nDROP TABLE IF EXISTS $t;\n" . $create[1] . ";\n");

    $formas = respaldo_formas_de_columnas($pdo, $tabla);
    $columnas = array_map('respaldo_identificador', array_keys($formas));
    if (!$columnas) {
        return 0;
    }
    $encabezado = "INSERT INTO $t (" . implode(', ', $columnas) . ") VALUES\n";

    // Sin buffer: no se carga la tabla entera en memoria
    $pdo->setAttribute(respaldo_atributo_sin_buffer(), false);
    $consulta = $pdo->query('SELECT ' . implode(', ', $columnas) . " FROM $t");
    $lote = [];
    $total = 0;
    while (($fila = $consulta->fetch()) !== false) {
        $valores = [];
        foreach ($fila as $campo => $valor) {
            if ($valor === null) {
                $valores[] = 'NULL';
            } elseif (is_float($valor)) {
                // Un DOUBLE puede llegar como float nativo (PHP 8.4): (string) lo redondearía a 14 dígitos; var_export lo conserva exacto
                $valores[] = var_export($valor, true);
            } elseif ($formas[$campo] === 'hex') {
                $valores[] = $valor === '' ? "''" : '0x' . bin2hex((string)$valor);
            } elseif ($formas[$campo] === 'bit' && ctype_digit((string)$valor)) {
                $valores[] = (string)$valor;
            } elseif ($formas[$campo] === 'bit') {
                // Si el driver entregara los bytes crudos del BIT, se escriben en hexadecimal
                $valores[] = '0x' . bin2hex((string)$valor);
            } else {
                $valores[] = $pdo->quote((string)$valor);
            }
        }
        $lote[] = '(' . implode(', ', $valores) . ')';
        $total++;
        if (count($lote) >= 200) {
            respaldo_escribir($gz, $encabezado . implode(",\n", $lote) . ";\n");
            $lote = [];
        }
    }
    $consulta->closeCursor();
    $pdo->setAttribute(respaldo_atributo_sin_buffer(), true);
    if ($lote) {
        respaldo_escribir($gz, $encabezado . implode(",\n", $lote) . ";\n");
    }
    return $total;
}

/**
 * Triggers de la base, sin el DEFINER (para poder restaurarlos con otro usuario).
 *
 * @param resource $gz
 */
function respaldo_volcar_triggers(PDO $pdo, $gz): int
{
    $nombres = [];
    foreach ($pdo->query('SHOW TRIGGERS')->fetchAll() as $fila) {
        $nombres[] = $fila['Trigger'];
    }
    if (!$nombres) {
        return 0;
    }
    respaldo_escribir($gz, "\n-- Triggers (opcionales: si el hosting no permite crearlos, el resto del respaldo ya está restaurado)\nDELIMITER ;;\n");
    foreach ($nombres as $nombre) {
        $fila = $pdo->query('SHOW CREATE TRIGGER ' . respaldo_identificador($nombre))->fetch();
        $sentencia = $fila['SQL Original Statement'] ?? '';
        $sentencia = preg_replace('/^CREATE\s+DEFINER\s*=\s*\S+\s+TRIGGER/i', 'CREATE TRIGGER', $sentencia);
        respaldo_escribir($gz, 'DROP TRIGGER IF EXISTS ' . respaldo_identificador($nombre) . ";;\n" . $sentencia . ";;\n");
    }
    respaldo_escribir($gz, "DELIMITER ;\n");
    return count($nombres);
}

/**
 * Lee un respaldo completo (así detecta archivos cortados o dañados) y devuelve las filas por tabla que declara el pie.
 *
 * @return array{filas: array<string,int>, bytes: int}
 * @throws RuntimeException si no se puede abrir o está incompleto
 */
function respaldo_leer(string $ruta): array
{
    $gz = @gzopen($ruta, 'rb');
    if ($gz === false) {
        throw new RuntimeException('No se pudo abrir el archivo de respaldo.');
    }
    $filas = [];
    $bytes = 0;
    $terminado = false;
    while (!gzeof($gz)) {
        $linea = gzgets($gz);
        if ($linea === false) {
            break;
        }
        $bytes += strlen($linea);
        if (strpos($linea, '-- @filas ') === 0 && preg_match('/^-- @filas (.+)=(\d+)\s*$/', $linea, $m)) {
            $filas[$m[1]] = (int)$m[2];
        } elseif (trim($linea) === '-- @fin') {
            $terminado = true;
        }
    }
    gzclose($gz);
    if (!$terminado) {
        throw new RuntimeException('El respaldo está incompleto o dañado: le falta el pie final.');
    }
    return ['filas' => $filas, 'bytes' => $bytes];
}
