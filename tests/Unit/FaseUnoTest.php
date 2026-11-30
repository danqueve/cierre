<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class FaseUnoTest extends TestCase
{
    public function test_reparte_comision_y_corrige_el_redondeo_en_el_ultimo_dia(): void
    {
        $partes = repartir_comision_por_dia([
            'LUNES' => ['efectivo' => 100, 'transferencia' => 0],
            'MARTES' => ['efectivo' => 200, 'transferencia' => 0],
            'MIERCOLES' => ['efectivo' => 50, 'transferencia' => 0],
        ], 6);

        $this->assertSame(21.0, redondear(array_sum($partes)));
        $this->assertSame(6.0, $partes['LUNES']);
        $this->assertSame(12.0, $partes['MARTES']);
        $this->assertSame(3.0, $partes['MIERCOLES']);
    }

    public function test_combinar_dia_suma_montos_y_conceptos(): void
    {
        $resultado = combinar_dia(
            ['efectivo' => 100, 'transferencia' => 50, 'gasto_monto' => 10, 'gasto_concepto' => 'Taxi'],
            ['efectivo' => 25, 'transferencia' => 75, 'gasto_monto' => 5, 'gasto_concepto' => 'Peaje'],
            'sumar'
        );

        $this->assertSame(125.0, $resultado['efectivo']);
        $this->assertSame(125.0, $resultado['transferencia']);
        $this->assertSame(15.0, $resultado['gasto_monto']);
        $this->assertSame('Taxi / Peaje', $resultado['gasto_concepto']);
    }

    public function test_combinar_dia_rechaza_un_modo_desconocido(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        combinar_dia(null, ['efectivo' => 100], 'acumular');
    }

    public function test_totales_mes_separa_semana_y_fecha_de_cobro(): void
    {
        // Una semana entera dentro de octubre: los dos criterios miden lo mismo (el bruto cobrado). Antes la fecha de
        // cobro sumaba además el saldo y el descuento (1.030) y los dos totales no eran comparables.
        // Cuándo difieren de verdad (semanas compartidas entre dos meses) lo prueba ReportesTest.
        $cierres = [[
            'fecha_inicio' => '2026-10-26',
            'dias' => [
                'LUNES' => ['efectivo' => 100, 'transferencia' => 0],
                'SABADO' => ['efectivo' => 900, 'transferencia' => 0],
            ],
            'saldo_favor' => 50,
            'descuento_creditos' => 20,
        ]];

        $totales = totales_mes($cierres, 10, 2026);
        $this->assertSame(1000.0, $totales['por_semana']);
        $this->assertSame(1000.0, $totales['por_fecha_cobro']);
    }

    public function test_kpis_periodo_suma_mejor_y_promedio_de_semanas(): void
    {
        $kpis = kpis_periodo([100, 250, 150]);
        $this->assertSame(500.0, $kpis['total']);
        $this->assertSame(250.0, $kpis['mejor']);
        $this->assertSame(166.67, $kpis['promedio']);
        $this->assertSame(3, $kpis['semanas']);
    }

    public function test_conciliar_rendicion_distingue_faltante_sobrante_y_cero(): void
    {
        $faltante = conciliar_rendicion(900, 100, 1000, 100);
        $sobrante = conciliar_rendicion(1100, 100, 1000, 100);
        $cero = conciliar_rendicion(1000, 100, 1000, 100);

        $this->assertSame(-100.0, $faltante['diferencia']);
        $this->assertSame('faltante', $faltante['estado']);
        $this->assertSame(100.0, $sobrante['diferencia']);
        $this->assertSame('sobrante', $sobrante['estado']);
        $this->assertSame(0.0, $cero['diferencia']);
        $this->assertSame('conciliada', $cero['estado']);
    }

    public function test_conciliar_rendicion_muestra_deuda_de_la_empresa_sin_pedir_entrega_negativa(): void
    {
        $resultado = conciliar_rendicion(0, 100, -100, 100);
        $this->assertSame(0.0, $resultado['diferencia']);
        $this->assertSame(0.0, $resultado['efectivo_a_entregar']);
        $this->assertSame(100.0, $resultado['empresa_debe']);
        $this->assertSame('empresa_debe', $resultado['estado']);
    }

    public function test_previsualizar_consolidacion_reemplaza_dias_y_conserva_tarifa_y_ajustes_destino(): void
    {
        $destino = [
            'tipo' => 'jornal',
            'fecha_inicio' => '2026-10-05',
            'valor_hora' => 1000,
            'saldo_favor' => 100,
            'descuento_creditos' => 50,
        ];
        $origen = [
            'tipo' => 'jornal',
            'fecha_inicio' => '2026-10-10',
            'valor_hora' => 9000,
            'saldo_favor' => 5000,
            'descuento_creditos' => 0,
        ];
        $diasDestino = [[
            'dia_semana' => 'LUNES',
            'hora_entrada' => '08:00:00',
            'hora_salida' => '09:00:00',
            'cruza_medianoche' => 0,
        ]];
        $diasOrigen = [[
            'dia_semana' => 'LUNES',
            'hora_entrada' => '08:00:00',
            'hora_salida' => '10:00:00',
            'cruza_medianoche' => 0,
        ]];

        $preview = previsualizar_consolidacion($destino, $diasDestino, $origen, $diasOrigen);

        $this->assertSame(['LUNES'], $preview['dias_conflicto']);
        $this->assertSame(1050.0, $preview['importe_destino_antes']);
        $this->assertSame(23000.0, $preview['importe_origen']);
        $this->assertSame(2050.0, $preview['importe_destino_despues']);
        $this->assertSame('2026-10-05', $preview['fecha_destino_despues']);
    }

}
