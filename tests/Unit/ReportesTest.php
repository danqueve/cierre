<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Los dos criterios mensuales ('semana' y 'fecha') y los desgloses de cobranzas y jornales.
 * Semana de ejemplo: lunes 2026-11-30, con el martes (1/12) y el sábado (5/12) ya en diciembre.
 */
final class ReportesTest extends TestCase
{
    private const CAMPOS = ['efectivo', 'transferencia', 'bruto', 'comision', 'gastos', 'saldo', 'descuento', 'neto'];

    /** @return array<string, mixed> */
    private function semanaCompartida(string $zona = 'Zona Este'): array
    {
        return [
            'id' => 1, 'zona' => $zona, 'fecha_inicio' => '2026-11-30', 'porcentaje_comision' => 6,
            'saldo_favor' => 5000, 'descuento_creditos' => 2000,
            'dias' => [
                'LUNES' => ['efectivo' => 100000, 'transferencia' => 0, 'gasto_monto' => 1000],
                'MARTES' => ['efectivo' => 0, 'transferencia' => 200000, 'gasto_monto' => 0],
                'SABADO' => ['efectivo' => 300000, 'transferencia' => 0, 'gasto_monto' => 4000],
            ],
        ];
    }

    public function test_una_semana_dentro_de_un_mes_da_lo_mismo_con_los_dos_criterios(): void
    {
        $cierre = [
            'fecha_inicio' => '2026-10-26', 'porcentaje_comision' => 6, 'saldo_favor' => 50, 'descuento_creditos' => 20,
            'dias' => ['LUNES' => ['efectivo' => 100, 'transferencia' => 0], 'SABADO' => ['efectivo' => 900, 'transferencia' => 0]],
        ];

        $this->assertSame(
            repartir_cobranza_por_mes($cierre, 'semana'),
            repartir_cobranza_por_mes($cierre, 'fecha')
        );
        $this->assertSame(['2026-10'], array_keys(repartir_cobranza_por_mes($cierre, 'fecha')));
    }

    public function test_por_semana_la_semana_compartida_cuenta_entera_en_el_mes_del_lunes(): void
    {
        $partes = repartir_cobranza_por_mes($this->semanaCompartida(), 'semana');

        $this->assertSame(['2026-11'], array_keys($partes));
        $this->assertSame(600000.0, $partes['2026-11']['bruto']);
        $this->assertSame(36000.0, $partes['2026-11']['comision']);
        $this->assertSame(5000.0, $partes['2026-11']['gastos']);
        $this->assertSame(561000.0, $partes['2026-11']['neto'], 'bruto - (comisión + saldo) + descuento');
    }

    public function test_por_fecha_cada_dia_cuenta_en_su_mes_y_los_ajustes_en_el_mes_del_sabado(): void
    {
        $partes = repartir_cobranza_por_mes($this->semanaCompartida(), 'fecha');

        $this->assertSame(['2026-11', '2026-12'], array_keys($partes));
        $nov = $partes['2026-11'];
        $this->assertSame(100000.0, $nov['bruto']);
        $this->assertSame(6000.0, $nov['comision']);
        $this->assertSame(1000.0, $nov['gastos']);
        $this->assertSame(0.0, $nov['saldo'], 'el saldo es de la semana: va al mes del sábado');
        $this->assertSame(94000.0, $nov['neto']);

        $dic = $partes['2026-12'];
        $this->assertSame(500000.0, $dic['bruto']);
        $this->assertSame(30000.0, $dic['comision']);
        $this->assertSame(5000.0, $dic['saldo']);
        $this->assertSame(2000.0, $dic['descuento']);
        $this->assertSame(467000.0, $dic['neto']);
    }

    public function test_la_semana_que_cruza_el_anio_se_reparte_entre_diciembre_y_enero(): void
    {
        $cierre = [
            'fecha_inicio' => '2026-12-28', 'porcentaje_comision' => 6, 'saldo_favor' => 0, 'descuento_creditos' => 0,
            'dias' => [
                'LUNES' => ['efectivo' => 10, 'transferencia' => 0], 'MIERCOLES' => ['efectivo' => 20, 'transferencia' => 0],
                'VIERNES' => ['efectivo' => 30, 'transferencia' => 0], 'SABADO' => ['efectivo' => 40, 'transferencia' => 0],
            ],
        ];

        // Lunes 28/12, miércoles 30/12, viernes 1/1 y sábado 2/1: el jueves 31/12 todavía es diciembre
        $partes = repartir_cobranza_por_mes($cierre, 'fecha');

        $this->assertSame(['2026-12', '2027-01'], array_keys($partes));
        $this->assertSame(30.0, $partes['2026-12']['bruto']);
        $this->assertSame(70.0, $partes['2027-01']['bruto']);
    }

    public function test_la_suma_de_los_meses_es_siempre_la_liquidacion_completa_sin_perder_centavos(): void
    {
        mt_srand(20261130);   // datos "al azar" pero siempre los mismos
        $lunes = ['2026-01-26', '2026-03-30', '2026-04-27', '2026-06-29', '2026-08-31', '2026-12-28', '2027-03-29'];
        foreach ($lunes as $l) {
            $dias = [];
            foreach (DIAS as $dia) {
                if (mt_rand(0, 4) === 0) {
                    continue;   // algunos días sin cobros
                }
                $dias[$dia] = [
                    'efectivo' => mt_rand(0, 99999999) / 100,
                    'transferencia' => mt_rand(0, 99999999) / 100,
                    'gasto_monto' => mt_rand(0, 500000) / 100,
                ];
            }
            $cierre = [
                'fecha_inicio' => $l, 'porcentaje_comision' => [6, 7.5, 5.25, 0, 100][mt_rand(0, 4)],
                'saldo_favor' => mt_rand(0, 300000) / 100, 'descuento_creditos' => mt_rand(0, 300000) / 100, 'dias' => $dias,
            ];

            $semana = array_values(repartir_cobranza_por_mes($cierre, 'semana'))[0];
            $suma = array_fill_keys(self::CAMPOS, 0.0);
            foreach (repartir_cobranza_por_mes($cierre, 'fecha') as $parte) {
                foreach (self::CAMPOS as $campo) {
                    $suma[$campo] = redondear($suma[$campo] + $parte[$campo]);
                }
            }
            foreach (self::CAMPOS as $campo) {
                $this->assertSame($semana[$campo], $suma[$campo], "$campo de la semana del $l");
            }
        }
    }

    public function test_el_desglose_por_zona_ordena_cuenta_y_totaliza(): void
    {
        $cierres = [
            $this->semanaCompartida('Zona Sur'),
            ['id' => 2, 'zona' => 'catamarca', 'fecha_inicio' => '2026-11-02', 'porcentaje_comision' => 6, 'saldo_favor' => 0, 'descuento_creditos' => 0,
             'dias' => ['LUNES' => ['efectivo' => 1000, 'transferencia' => 500, 'gasto_monto' => 0]]],
            ['id' => 3, 'zona' => 'Zona Sur', 'fecha_inicio' => '2026-11-02', 'porcentaje_comision' => 6, 'saldo_favor' => 0, 'descuento_creditos' => 0,
             'dias' => ['LUNES' => ['efectivo' => 200, 'transferencia' => 0, 'gasto_monto' => 0]]],
            ['id' => 4, 'zona' => 'Leales', 'fecha_inicio' => '2026-10-26', 'porcentaje_comision' => 6, 'saldo_favor' => 0, 'descuento_creditos' => 0,
             'dias' => ['LUNES' => ['efectivo' => 99999, 'transferencia' => 0, 'gasto_monto' => 0]]],
        ];

        $d = desglose_cobranzas_mes($cierres, 2026, 11, 'semana');

        $this->assertSame(['catamarca', 'Zona Sur'], array_column($d['filas'], 'clave'), 'ordenado sin distinguir mayúsculas; la semana de octubre no entra');
        $this->assertSame(2, $d['filas'][1]['cierres'], 'dos cierres de Zona Sur en noviembre');
        $this->assertSame(600200.0, $d['filas'][1]['bruto']);
        $this->assertSame(601700.0, $d['totales']['bruto']);
        $this->assertSame(3, $d['totales']['cierres']);
    }

    public function test_el_detalle_por_semana_rotula_la_semana_compartida_con_el_otro_mes(): void
    {
        $cierres = [$this->semanaCompartida()];

        $porSemanaNov = desglose_cobranzas_mes($cierres, 2026, 11, 'semana', 'semana');
        $this->assertSame('2026-12', $porSemanaNov['filas'][0]['compartida_con']);
        $this->assertSame([], desglose_cobranzas_mes($cierres, 2026, 12, 'semana', 'semana')['filas'], 'por semana no aparece en diciembre');

        $porFechaDic = desglose_cobranzas_mes($cierres, 2026, 12, 'fecha', 'semana');
        $this->assertSame('2026-11', $porFechaDic['filas'][0]['compartida_con']);
        $this->assertSame(500000.0, $porFechaDic['filas'][0]['bruto']);
    }

    public function test_las_semanas_compartidas_explican_la_diferencia_entre_los_dos_totales(): void
    {
        $cierres = [$this->semanaCompartida()];

        $nov = comparar_criterios_mes($cierres, 2026, 11);
        $this->assertSame(600000.0, $nov['semana']['bruto']);
        $this->assertSame(100000.0, $nov['fecha']['bruto']);
        $this->assertSame(-500000.0, $nov['diferencia_bruto']);
        $this->assertCount(1, $nov['compartidas']);
        $this->assertSame('2026-11-30', $nov['compartidas'][0]['lunes']);
        $this->assertSame(600000.0, $nov['compartidas'][0]['bruto_semana']);
        $this->assertSame(600000.0, $nov['compartidas'][0]['en_este_mes_por_semana']);
        $this->assertSame(100000.0, $nov['compartidas'][0]['en_este_mes_por_fecha']);

        $dic = comparar_criterios_mes($cierres, 2026, 12);
        $this->assertSame(0.0, $dic['semana']['bruto']);
        $this->assertSame(500000.0, $dic['fecha']['bruto']);
        $this->assertSame(500000.0, $dic['diferencia_bruto']);
        $this->assertSame(0.0, $nov['diferencia_bruto'] + $dic['diferencia_bruto'], 'lo que sale de un mes entra en el otro');
    }

    public function test_si_los_dos_criterios_coinciden_no_hay_semanas_que_explicar(): void
    {
        $cierre = ['id' => 9, 'zona' => 'Leales', 'fecha_inicio' => '2026-10-26', 'porcentaje_comision' => 6, 'saldo_favor' => 10, 'descuento_creditos' => 0,
                   'dias' => ['LUNES' => ['efectivo' => 100, 'transferencia' => 0, 'gasto_monto' => 0]]];

        $c = comparar_criterios_mes([$cierre], 2026, 10);

        $this->assertSame(0.0, $c['diferencia_bruto']);
        $this->assertSame(0.0, $c['diferencia_neto']);
        $this->assertSame([], $c['compartidas']);
    }

    public function test_totales_mes_mide_lo_mismo_con_los_dos_criterios(): void
    {
        $cierres = [[
            'fecha_inicio' => '2026-10-26', 'saldo_favor' => 50, 'descuento_creditos' => 20,
            'dias' => ['LUNES' => ['efectivo' => 100, 'transferencia' => 0], 'SABADO' => ['efectivo' => 900, 'transferencia' => 0]],
        ]];

        $this->assertSame(['por_semana' => 1000.0, 'por_fecha_cobro' => 1000.0], totales_mes($cierres, 10, 2026));
    }

    public function test_totales_mes_solo_difiere_en_las_semanas_compartidas(): void
    {
        $cierres = [$this->semanaCompartida()];

        $this->assertSame(['por_semana' => 600000.0, 'por_fecha_cobro' => 100000.0], totales_mes($cierres, 11, 2026));
        $this->assertSame(['por_semana' => 0.0, 'por_fecha_cobro' => 500000.0], totales_mes($cierres, 12, 2026));
    }

    public function test_el_criterio_desconocido_cae_en_por_semana(): void
    {
        $this->assertSame('semana', criterio_mes('cualquier-cosa'));
        $this->assertSame('semana', criterio_mes(null));
        $this->assertSame('fecha', criterio_mes('fecha'));
        $this->assertSame('Noviembre', nombre_mes_de_clave('2026-11'));
    }

    public function test_la_serie_semanal_rellena_con_ceros_marca_la_mejor_semana_y_calcula_variaciones(): void
    {
        // El jueves 26/11 pertenece a la semana del lunes 23/11: las 4 semanas son 2/11, 9/11, 16/11 y 23/11
        $serie = armar_serie_semanal(['2026-11-02' => 150.5, '2026-11-16' => 100, '2026-11-23' => '150'], '2026-11-26', 4);

        $this->assertSame(['2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23'], array_column($serie, 'lunes'));
        $this->assertSame([150.5, 0.0, 100.0, 150.0], array_column($serie, 'total'));
        $this->assertSame([false, true, false, false], array_column($serie, 'sin_datos'));
        $this->assertSame([null, -100.0, null, 50.0], array_column($serie, 'variacion'), 'sin variación cuando la semana anterior no tuvo cobros');
        $this->assertSame([true, false, false, false], array_column($serie, 'mejor'));
    }

    public function test_la_serie_semanal_cruza_el_cambio_de_anio_y_sin_datos_no_marca_mejor(): void
    {
        $serie = armar_serie_semanal([], '2027-01-05', 3);

        $this->assertSame(['2026-12-21', '2026-12-28', '2027-01-04'], array_column($serie, 'lunes'));
        $this->assertSame([false, false, false], array_column($serie, 'mejor'));
        $this->assertSame([true, true, true], array_column($serie, 'sin_datos'));
    }

    public function test_jornales_por_empleado_cuentan_en_el_mes_del_lunes_con_extras_y_descuentos(): void
    {
        $semana = static function (string $lunes, string $nombre, float $vh, float $extras, float $desc, array $detalles): array {
            return ['zona' => $nombre, 'fecha_inicio' => $lunes, 'valor_hora' => $vh, 'saldo_favor' => $extras, 'descuento_creditos' => $desc, 'detalles' => $detalles];
        };
        $ocho = static function (string $dia): array {
            return ['dia_semana' => $dia, 'hora_entrada' => '09:00:00', 'hora_salida' => '17:00:00', 'cruza_medianoche' => 0];
        };
        $cierres = [
            $semana('2026-11-02', 'Lourdes', 3000, 1000, 500, [$ocho('LUNES'), $ocho('MARTES')]),
            $semana('2026-11-09', 'Lourdes', 3500, 0, 0, [$ocho('LUNES')]),
            $semana('2026-11-09', 'Carla', 4000, 0, 0, [['dia_semana' => 'LUNES', 'hora_entrada' => '09:00:00', 'hora_salida' => null, 'cruza_medianoche' => 0]]),
            $semana('2026-11-30', 'Lourdes', 3000, 0, 0, [$ocho('LUNES')]),   // semana de noviembre: cuenta en noviembre
            $semana('2026-10-26', 'Lourdes', 3000, 0, 0, [$ocho('LUNES')]),   // otro mes
        ];

        $d = desglose_jornales_mes($cierres, 2026, 11);

        $this->assertSame(['Carla', 'Lourdes'], array_column($d['filas'], 'clave'));
        $carla = $d['filas'][0];
        $this->assertSame(1, $carla['turnos_invalidos'], 'un turno sin salida no suma horas');
        $this->assertSame(0.0, $carla['total']);
        $lourdes = $d['filas'][1];
        $this->assertSame(3, $lourdes['semanas'], 'las semanas del 2, 9 y 30 de noviembre; la del 26/10 es de octubre');
        $this->assertSame(1920, $lourdes['minutos'], '4 turnos de 8 horas');
        $this->assertSame(100000.0, $lourdes['subtotal'], '16 h x 3.000 + 8 h x 3.500 + 8 h x 3.000');
        $this->assertSame(1000.0, $lourdes['extras']);
        $this->assertSame(500.0, $lourdes['descuento']);
        $this->assertSame(100500.0, $lourdes['total'], 'subtotal + extras - descuentos');
        $this->assertSame(100500.0, $d['totales']['total']);
        $this->assertSame(4, $d['totales']['semanas']);
        $this->assertSame(1, $d['totales']['turnos_invalidos']);
    }
}
