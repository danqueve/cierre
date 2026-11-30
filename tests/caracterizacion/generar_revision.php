<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo por consola.\n");
}

require dirname(__DIR__, 2) . '/includes/db.php';

$cierres = $pdo->query(
    "SELECT id, tipo, zona, zona_id, empleado_id, fecha_inicio, valor_hora,
            saldo_favor, descuento_creditos, porcentaje_comision
       FROM cierres_semanales
      WHERE vigente = 1 AND WEEKDAY(fecha_inicio) <> 0
      ORDER BY id"
)->fetchAll();

$coincidencias = $pdo->prepare(
    "SELECT id, tipo, zona, fecha_inicio, valor_hora, saldo_favor,
            descuento_creditos, porcentaje_comision
       FROM cierres_semanales
      WHERE vigente = 1 AND tipo = ?
        AND DATE_SUB(fecha_inicio, INTERVAL WEEKDAY(fecha_inicio) DAY) = ?
        AND ((? = 'cobranza' AND zona_id = ?) OR (? = 'jornal' AND empleado_id = ?))
      ORDER BY id"
);
$buscarDias = $pdo->prepare(
    'SELECT dia_semana, efectivo, transferencia, gasto_monto, hora_entrada, hora_salida
       FROM detalles_diarios WHERE cierre_id = ?'
);

$liquidar = static function (array $cierre, array $dias): array {
    return tipo_de_cierre($cierre) === 'jornal'
        ? liquidar_jornal(
            turnos_desde_detalles($dias),
            $cierre['valor_hora'],
            $cierre['saldo_favor'],
            $cierre['descuento_creditos']
        )
        : liquidar_cobranza(
            $dias,
            $cierre['saldo_favor'],
            $cierre['descuento_creditos'],
            $cierre['porcentaje_comision']
        );
};

$dias_con_datos = static function (array $dias, string $tipo): array {
    $resultado = [];
    foreach ($dias as $dia) {
        $ocupado = $tipo === 'jornal'
            ? trim((string)($dia['hora_entrada'] ?? '')) !== '' || trim((string)($dia['hora_salida'] ?? '')) !== ''
            : (float)$dia['efectivo'] + (float)$dia['transferencia'] + (float)$dia['gasto_monto'] > 0;
        if ($ocupado) {
            $resultado[$dia['dia_semana']] = true;
        }
    }
    return $resultado;
};

$importe_liquidado = static function (array $liq, string $tipo): float {
    return $tipo === 'jornal' ? $liq['total'] : $liq['bruto'];
};

$filas = [];
foreach ($cierres as $cierre) {
    $lunes = semana_lunes($cierre['fecha_inicio']);
    $entidadId = $cierre['tipo'] === 'jornal' ? $cierre['empleado_id'] : $cierre['zona_id'];
    $coincidencias->execute([
        $cierre['tipo'],
        $lunes,
        $cierre['tipo'],
        $entidadId,
        $cierre['tipo'],
        $entidadId,
    ]);

    $pares = [];
    foreach ($coincidencias->fetchAll() as $candidato) {
        $buscarDias->execute([(int)$candidato['id']]);
        $candidato['dias'] = $buscarDias->fetchAll();
        $candidato['liq'] = $liquidar($candidato, $candidato['dias']);
        $pares[] = $candidato;
    }

    $buscarDias->execute([(int)$cierre['id']]);
    $cierre['dias'] = $buscarDias->fetchAll();
    $liq = $liquidar($cierre, $cierre['dias']);
    $propios = $dias_con_datos($cierre['dias'], $cierre['tipo']);
    $idsPares = [];
    $diasPares = [];
    $diasConflicto = [];
    $importePares = 0.0;
    foreach ($pares as $par) {
        if ((int)$par['id'] === (int)$cierre['id']) {
            continue;
        }
        $idsPares[] = (int)$par['id'];
        $importePares = redondear($importePares + $importe_liquidado($par['liq'], $cierre['tipo']));
        $ocupados = $dias_con_datos($par['dias'], $cierre['tipo']);
        foreach (array_keys($ocupados) as $dia) {
            $diasPares[$dia] = true;
            if (isset($propios[$dia])) {
                $diasConflicto[$dia] = true;
            }
        }
    }

    $importePropio = $importe_liquidado($liq, $cierre['tipo']);
    $filas[] = [
        (int)$cierre['id'],
        $cierre['tipo'],
        $cierre['zona'],
        $cierre['fecha_inicio'],
        $lunes,
        $idsPares ? implode(', ', $idsPares) : 'Sin otro cierre activo esa semana',
        $importePropio,
        $importePares,
        redondear($importePropio + $importePares),
        $cierre['tipo'] === 'jornal' ? (int)$liq['minutos'] : '',
        implode(', ', array_keys($propios)),
        implode(', ', array_keys($diasPares)),
        implode(', ', array_keys($diasConflicto)) ?: 'Sin colisión diaria detectada',
        'Pendiente',
        '',
    ];
}

$encabezados = [
    'ID cierre suelto',
    'Tipo',
    'Zona / empleado',
    'Fecha guardada',
    'Lunes normalizado',
    'Cierres candidatos (misma entidad y semana)',
    'Importe actual del cierre (bruto / total jornal)',
    'Importe actual de candidatos',
    'Escenario hipotético si se suman',
    'Minutos actuales (jornales)',
    'Días con datos en el cierre suelto',
    'Días con datos en candidatos',
    'Días con posible conflicto',
    'Decisión (Fusionar-Reemplazar / Fusionar-Sumar / Mover / Anular / Investigar)',
    'Motivo / observaciones del usuario',
];

$esc = static function (string $valor): string {
    return htmlspecialchars($valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
};
$columna = static function (int $numero): string {
    $nombre = '';
    while ($numero > 0) {
        $numero--;
        $nombre = chr(65 + ($numero % 26)) . $nombre;
        $numero = intdiv($numero, 26);
    }
    return $nombre;
};
$xmlFila = static function (array $valores, int $fila) use ($esc, $columna): string {
    $xml = '<row r="' . $fila . '">';
    foreach ($valores as $i => $valor) {
        $celda = $columna($i + 1) . $fila;
        if (is_int($valor) || is_float($valor)) {
            $xml .= '<c r="' . $celda . '"><v>' . sprintf('%.2f', $valor) . '</v></c>';
        } else {
            $texto = $esc((string)$valor);
            $xml .= '<c r="' . $celda . '" t="inlineStr"><is><t xml:space="preserve">' . $texto . '</t></is></c>';
        }
    }
    return $xml . '</row>';
};

$sheetRows = $xmlFila($encabezados, 1);
foreach ($filas as $i => $fila) {
    $sheetRows .= $xmlFila($fila, $i + 2);
}
$ultimaColumna = $columna(count($encabezados));
$ultimaFila = count($filas) + 1;
$sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
    . '<sheetFormatPr defaultRowHeight="18"/><sheetData>' . $sheetRows . '</sheetData>'
    . '<autoFilter ref="A1:' . $ultimaColumna . $ultimaFila . '"/></worksheet>';

$ruta = __DIR__ . '/revision_cierres_sueltos.xlsx';
$zip = new ZipArchive();
if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('No se pudo crear el archivo Excel de revisión.');
}
$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '</Types>');
$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>');
$zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
    . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<sheets><sheet name="Revisión" sheetId="1" r:id="rId1"/></sheets></workbook>');
$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '</Relationships>');
$zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
$zip->close();

echo 'Hoja generada: ' . $ruta . PHP_EOL;
echo 'Casos incluidos: ' . count($filas) . PHP_EOL;
