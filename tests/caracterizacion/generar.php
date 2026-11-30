<?php
/**
 * Fotografía de los importes de cada cierre con las fórmulas que había ANTES de centralizarlas
 * en includes/calculos.php (las de ver_cierre.php para cobranzas y las de liquidar_horas.php para jornales).
 *
 * Uso:   php tests/caracterizacion/generar.php
 * Salida: tests/caracterizacion/snapshot.json
 *
 * El snapshot contiene importes reales: está en el .gitignore y NO se sube al repositorio.
 * Lo usa tests/CaracterizacionTest.php para comprobar que calculos.php no cambió ningún monto.
 * Cada cierre guarda un hash de sus datos de entrada: si después se corrigen datos (Fase 2),
 * ese cierre se saltea en la comparación en vez de dar un falso error.
 */

if (PHP_SAPI !== 'cli') {
    exit("Solo por consola.\n");
}

$raiz = dirname(__DIR__, 2);
require __DIR__ . '/entrada.php';

// Misma lectura del .env que includes/db.php (sin sesión ni cabeceras)
$env = [];
foreach (file($raiz . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
    if (strpos(trim($linea), '#') === 0 || strpos($linea, '=') === false) continue;
    [$k, $v] = explode('=', $linea, 2);
    $env[trim($k)] = trim($v);
}
$pdo = new PDO(
    'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ';dbname=' . ($env['DB_NAME'] ?? 'c2881399_cierres') . ';charset=utf8mb4',
    $env['DB_USER'] ?? 'root', $env['DB_PASS'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$cierres = $pdo->query('SELECT * FROM cierres_semanales ORDER BY id')->fetchAll();
$stmtDet = $pdo->prepare("SELECT * FROM detalles_diarios WHERE cierre_id = ? ORDER BY FIELD(dia_semana, 'LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO')");

$salida = ['generado' => date('c'), 'criterio_tipo' => 'valor_hora > 0 => jornal', 'cierres' => []];

foreach ($cierres as $c) {
    $stmtDet->execute([$c['id']]);
    $detalles = $stmtDet->fetchAll();

    $hash = hash_entrada($c, $detalles);   // si los datos cambian, el cierre ya no es comparable

    if ((float)$c['valor_hora'] > 0) {
        // ── Jornal: fórmulas de liquidar_horas.php ──
        $totalMinutos = 0;
        foreach ($detalles as $d) {
            if ($d['hora_entrada'] && $d['hora_salida']) {
                $diff = (strtotime($d['hora_salida']) - strtotime($d['hora_entrada'])) / 60;
                if ($diff < 0) $diff += 24 * 60;
                $totalMinutos += $diff;
            }
        }
        $subtotal  = ($totalMinutos / 60) * $c['valor_hora'];
        $saldo     = $c['saldo_favor'] ?? 0;
        $descuento = $c['descuento_creditos'] ?? 0;
        $salida['cierres'][$c['id']] = [
            'tipo' => 'jornal', 'hash' => $hash,
            'minutos' => (int)$totalMinutos, 'subtotal' => $subtotal, 'total_pagar' => $subtotal + $saldo - $descuento,
        ];
    } else {
        // ── Cobranza: fórmulas de ver_cierre.php ──
        $ef = $tr = $gasto = 0;
        foreach ($detalles as $d) {
            $ef    += $d['efectivo'];
            $tr    += $d['transferencia'];
            $gasto += $d['gasto_monto'];
        }
        $bruto     = $ef + $tr;
        $pct       = (float)($c['porcentaje_comision'] ?? 6);
        $comision  = $bruto * $pct / 100;
        $saldo     = $c['saldo_favor'];
        $desc      = $c['descuento_creditos'] ?? 0;
        $salida['cierres'][$c['id']] = [
            'tipo' => 'cobranza', 'hash' => $hash,
            'efectivo' => $ef, 'transferencia' => $tr, 'bruto' => $bruto, 'gastos' => $gasto, 'comision' => $comision,
            'a_cobrar' => ($comision + $saldo) - ($gasto + $desc),
            'neto_rendir' => $bruto - ($comision + $saldo) + $desc,
        ];
    }
}

$ruta = __DIR__ . '/snapshot.json';
file_put_contents($ruta, json_encode($salida, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION));

$n = $salida['cierres'];
$cob = count(array_filter($n, fn($x) => $x['tipo'] === 'cobranza'));
echo "Snapshot generado: " . count($n) . " cierres ($cob cobranzas, " . (count($n) - $cob) . " jornales)\n";
echo "Archivo: $ruta\n";
