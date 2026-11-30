<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Exportación a CSV para Excel en castellano. */
final class ExportarTest extends TestCase
{
    public function test_los_importes_van_con_coma_decimal_dos_decimales_y_sin_separador_de_miles(): void
    {
        $this->assertSame('1234,50', csv_importe(1234.5));
        $this->assertSame('12345678,00', csv_importe('12345678'));
        $this->assertSame('-1000,00', csv_importe(-1000));
        $this->assertSame('0,00', csv_importe(0));
        $this->assertSame('0,00', csv_importe(-0.001), 'nunca "-0,00"');
        $this->assertSame('0,01', csv_importe(0.005), 'medio centavo redondea hacia arriba, como en todo el sistema');
    }

    public function test_cada_tipo_de_celda_se_escribe_como_corresponde(): void
    {
        $this->assertSame('', csv_celda(null));
        $this->assertSame('7', csv_celda(7));
        $this->assertSame('1234,50', csv_celda(1234.5));
        $this->assertSame('-5,00', csv_celda(-5.0), 'un importe negativo sigue siendo un número, no una fórmula');
        $this->assertSame('Zona Este', csv_celda('Zona Este'));
        $this->assertSame('30/11/2026', csv_celda('30/11/2026'));
    }

    /**
     * @dataProvider textosConFormula
     */
    public function test_un_texto_que_parece_una_formula_se_neutraliza(string $texto, string $esperado): void
    {
        $this->assertSame($esperado, csv_celda($texto));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function textosConFormula(): array
    {
        return [
            'igual' => ['=SUMA(A1:A9)', "'=SUMA(A1:A9)"],
            'mas' => ['+54911', "'+54911"],
            'menos' => ['-cmd|calc', "'-cmd|calc"],
            'arroba' => ['@SUM(1)', "'@SUM(1)"],
            'tabulacion' => ["\tX", "'\tX"],
        ];
    }

    public function test_los_textos_con_separador_comillas_o_saltos_van_entre_comillas(): void
    {
        $this->assertSame('"a;b"', csv_celda('a;b'));
        $this->assertSame('"dijo ""hola"""', csv_celda('dijo "hola"'));
        $this->assertSame("\"línea 1\nlínea 2\"", csv_celda("línea 1\nlínea 2"));
    }

    public function test_la_fila_usa_punto_y_coma_y_termina_en_crlf(): void
    {
        $this->assertSame("Zona Sur;3;150000,25;\r\n", csv_fila(['Zona Sur', 3, 150000.25, null]));
    }

    public function test_el_documento_empieza_con_el_bom_de_utf8_para_que_excel_respete_las_tildes(): void
    {
        $doc = csv_documento([['Zona', 'Total'], ['Tafí del Valle', 10.5]]);

        $this->assertSame("\xEF\xBB\xBF", substr($doc, 0, 3));
        $this->assertSame("\xEF\xBB\xBFZona;Total\r\nTafí del Valle;10,50\r\n", $doc);
        $this->assertTrue(mb_check_encoding($doc, 'UTF-8'));
    }

    public function test_el_documento_se_lee_de_vuelta_como_un_csv_de_excel_con_las_mismas_celdas(): void
    {
        $doc = csv_documento([
            ['Zona', 'Cierres', 'Total bruto'],
            ['Tafí; del "Valle"', 3, 1234567.5],
            ['=SUMA(A1)', 1, -0.004],
        ]);

        $lineas = explode("\r\n", rtrim(substr($doc, 3), "\r\n"));
        $this->assertCount(3, $lineas);
        // El cuarto parámetro vacío es el estándar RFC 4180 (sin carácter de escape): PHP 8.4 exige indicarlo
        $this->assertSame(['Zona', 'Cierres', 'Total bruto'], str_getcsv($lineas[0], ';', '"', ''));
        $this->assertSame(['Tafí; del "Valle"', '3', '1234567,50'], str_getcsv($lineas[1], ';', '"', ''));
        $this->assertSame(["'=SUMA(A1)", '1', '0,00'], str_getcsv($lineas[2], ';', '"', ''));
    }

    /** Semana compartida: lunes 30/11 (noviembre) con martes y sábado ya en diciembre. @return array<string, mixed> */
    private function semanaCompartida(): array
    {
        return [
            'id' => 1, 'zona' => 'Zona Este', 'fecha_inicio' => '2026-11-30', 'porcentaje_comision' => 6, 'saldo_favor' => 5000, 'descuento_creditos' => 2000,
            'dias' => [
                'LUNES' => ['efectivo' => 100000, 'transferencia' => 0, 'gasto_monto' => 1000],
                'MARTES' => ['efectivo' => 0, 'transferencia' => 200000, 'gasto_monto' => 0],
                'SABADO' => ['efectivo' => 300000, 'transferencia' => 0, 'gasto_monto' => 4000],
            ],
        ];
    }

    public function test_el_csv_de_cobranzas_trae_los_totales_de_la_pantalla_y_los_dos_criterios(): void
    {
        $cierres = [$this->semanaCompartida()];
        $reporte = [
            'mes' => 11, 'anio' => 2026, 'zona' => 'todas', 'criterio' => 'fecha', 'es_detalle' => false,
            'desglose' => desglose_cobranzas_mes($cierres, 2026, 11, 'fecha'),
            'comparacion' => comparar_criterios_mes($cierres, 2026, 11),
        ];

        $filas = filas_csv_cobranzas($reporte);
        $doc = csv_documento($filas);

        $this->assertSame(['Zona', 'Todas las zonas'], $filas[2]);
        $this->assertContains(['TOTALES', 1, 100000.0, 0.0, 100000.0, 6000.0, 1000.0, 0.0, 0.0, 94000.0], $filas);
        $this->assertContains(['Por semana', 600000.0], $filas);
        $this->assertContains(['Por fecha de cobro', 100000.0], $filas);
        $this->assertContains(['Diferencia', -500000.0], $filas);
        $this->assertStringContainsString("TOTALES;1;100000,00;0,00;100000,00;6000,00;1000,00;0,00;0,00;94000,00\r\n", $doc);
        $this->assertStringContainsString("Diferencia;-500000,00\r\n", $doc);
        $this->assertStringContainsString('Por fecha de cobro (cada día en su mes', $doc);
    }

    public function test_el_csv_del_detalle_por_zona_rotula_la_semana_compartida(): void
    {
        $cierres = [$this->semanaCompartida()];
        $reporte = [
            'mes' => 12, 'anio' => 2026, 'zona' => 'Zona Este', 'criterio' => 'fecha', 'es_detalle' => true,
            'desglose' => desglose_cobranzas_mes($cierres, 2026, 12, 'fecha', 'semana'),
            'comparacion' => comparar_criterios_mes($cierres, 2026, 12),
        ];

        $filas = filas_csv_cobranzas($reporte);

        $this->assertSame('Semana del', $filas[5][0]);
        $this->assertSame('30/11/2026 (compartida con noviembre)', $filas[6][0]);
        $this->assertSame(500000.0, $filas[6][4], 'en diciembre entran 500.000 de esa semana por fecha de cobro');
    }

    public function test_el_csv_de_jornales_pasa_los_minutos_a_horas_decimales(): void
    {
        $reporte = ['mes' => 10, 'anio' => 2026, 'desglose' => [
            'filas' => [['clave' => 'Empleado Uno', 'semanas' => 4, 'minutos' => 9010, 'subtotal' => 450500.0, 'extras' => 100000.0, 'descuento' => 5000.0, 'total' => 545500.0, 'turnos_invalidos' => 1]],
            'totales' => ['semanas' => 4, 'minutos' => 9010, 'subtotal' => 450500.0, 'extras' => 100000.0, 'descuento' => 5000.0, 'total' => 545500.0, 'turnos_invalidos' => 1],
        ]];

        $doc = csv_documento(filas_csv_jornales($reporte));

        // 9.010 minutos = 150,17 horas
        $this->assertStringContainsString("Empleado Uno;4;150,17;450500,00;100000,00;5000,00;545500,00;1\r\n", $doc);
        $this->assertStringContainsString("TOTALES;4;150,17;", $doc);
    }

    public function test_los_nombres_de_archivo_del_reporte_incluyen_periodo_criterio_y_zona(): void
    {
        $base = ['mes' => 3, 'anio' => 2026, 'criterio' => 'fecha', 'es_detalle' => false, 'zona' => 'todas'];

        $this->assertSame('cobranzas_2026-03_fecha.csv', nombre_csv_reporte('cobranzas', $base));
        $this->assertSame('cobranzas_2026-03_fecha_Zona_Este.csv', nombre_csv_reporte('cobranzas', ['es_detalle' => true, 'zona' => 'Zona Este'] + $base));
        $this->assertSame('jornales_2026-03.csv', nombre_csv_reporte('jornales', $base));
    }

    public function test_el_nombre_de_archivo_solo_tiene_caracteres_seguros(): void
    {
        $this->assertSame('Reporte_Octubre_2026_Zona_Este.csv', csv_nombre_archivo('Reporte Octubre 2026 / Zona Este!'));
        $this->assertSame('reporte.csv', csv_nombre_archivo('???'));
        $this->assertSame('a_b.csv', csv_nombre_archivo('../a\\b"'));
    }
}
