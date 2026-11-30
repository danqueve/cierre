<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CobranzaTest extends TestCase
{
    /** Semana inventada: cada fila es [efectivo, transferencia, gasto]. */
    private function semana(array $filas): array
    {
        $dias = [];
        foreach ($filas as $i => [$ef, $tr, $gasto]) {
            $dias[] = ['dia_semana' => DIAS[$i], 'efectivo' => $ef, 'transferencia' => $tr, 'gasto_monto' => $gasto];
        }
        return $dias;
    }

    private function semanaTipica(): array
    {
        return $this->semana([
            [100000, 50000, 2000],
            [80000.50, 20000.25, 0],
            [0, 0, 0],
            [120000, 30000, 5000],
            [90000, 10000, 0],
            [40000, 0, 3000],
        ]);
    }

    public function test_liquida_una_semana_con_saldo_a_favor_y_descuento_de_creditos(): void
    {
        $dias = $this->semanaTipica();

        $liq = liquidar_cobranza($dias, 15000, 4000.50, 6);

        $this->assertSame(430000.50, $liq['efectivo']);
        $this->assertSame(110000.25, $liq['transferencia']);
        $this->assertSame(540000.75, $liq['bruto']);
        $this->assertSame(10000.0, $liq['gastos']);
        $this->assertSame(32400.05, $liq['comision']);
        $this->assertSame(33399.55, $liq['a_cobrar']);
        $this->assertSame(496601.20, $liq['neto_rendir']);
        $this->assertSame(386600.95, $liq['efectivo_a_rendir']);
    }

    public function test_la_comision_de_medio_centavo_exacto_sube(): void
    {
        // 540.000,75 x 6 % = 32.400,045
        $liq = liquidar_cobranza($this->semanaTipica(), 0, 0, 6);

        $this->assertSame(32400.05, $liq['comision']);
    }

    /**
     * @dataProvider semanasVarias
     * @param int|float|string|null $saldo
     * @param int|float|string|null $descuento
     * @param int|float|string|null $pct
     */
    public function test_a_cobrar_mas_neto_a_rendir_siempre_es_bruto_menos_gastos($saldo, $descuento, $pct): void
    {
        $liq = liquidar_cobranza($this->semanaTipica(), $saldo, $descuento, $pct);

        $this->assertSame(
            redondear($liq['bruto'] - $liq['gastos']),
            redondear($liq['a_cobrar'] + $liq['neto_rendir'])
        );
    }

    public static function semanasVarias(): array
    {
        return [
            'sin ajustes'                  => [0, 0, 6],
            'con saldo a favor'            => [15000, 0, 6],
            'con descuento'                => [0, 4000.50, 6],
            'con ambos'                    => [15000, 4000.50, 6],
            'comisión con decimales'       => [1234.56, 789.01, 6.35],
            'comisión alta'                => [0, 0, 12.5],
            'textos numéricos de la base'  => ['15000.00', '4000.50', '6.00'],
            'valores nulos'                => [null, null, null],
        ];
    }

    public function test_la_comision_usa_el_porcentaje_del_cierre(): void
    {
        $dias = $this->semana([[900000, 100000, 0]]);

        $liq = liquidar_cobranza($dias, 0, 0, 6.5);

        $this->assertSame(65000.0, $liq['comision']);
        $this->assertSame(6.5, $liq['pct']);
    }

    public function test_sin_porcentaje_se_usa_el_de_por_defecto(): void
    {
        $dias = $this->semana([[1000000, 0, 0]]);

        $liq = liquidar_cobranza($dias, 0, 0, null);

        $this->assertSame(COMISION_DEFAULT, $liq['pct']);
        $this->assertSame(60000.0, $liq['comision']);
    }

    public function test_si_las_transferencias_cubren_la_comision_la_empresa_le_debe_al_cobrador(): void
    {
        $dias = $this->semana([[10000, 490000, 0]]);

        $liq = liquidar_cobranza($dias, 0, 0, 6);

        $this->assertSame(500000.0, $liq['bruto']);
        $this->assertSame(30000.0, $liq['comision']);
        $this->assertSame(-20000.0, $liq['efectivo_a_rendir']);
    }

    public function test_una_semana_sin_movimientos_da_todo_en_cero(): void
    {
        $liq = liquidar_cobranza([], 0, 0, 6);

        foreach (['efectivo', 'transferencia', 'bruto', 'gastos', 'comision', 'a_cobrar', 'neto_rendir', 'efectivo_a_rendir'] as $campo) {
            $this->assertSame(0.0, $liq[$campo], $campo);
        }
    }

    public function test_acepta_los_textos_y_nulos_tal_como_los_devuelve_la_base(): void
    {
        $filasDeLaBase = [
            ['efectivo' => '100000.00', 'transferencia' => '50000.00', 'gasto_monto' => '2000.00'],
            ['efectivo' => null, 'transferencia' => '0.00', 'gasto_monto' => null],
        ];

        $liq = liquidar_cobranza($filasDeLaBase, '0.00', null, '6.00');

        $this->assertSame(150000.0, $liq['bruto']);
        $this->assertSame(2000.0, $liq['gastos']);
        $this->assertSame(9000.0, $liq['comision']);
    }

    public function test_los_descuentos_de_gastos_y_creditos_reducen_lo_que_cobra_el_cobrador(): void
    {
        $dias = $this->semana([[100000, 0, 8000]]);

        $liq = liquidar_cobranza($dias, 0, 1000, 6);

        // 6.000 de comisión - (8.000 de gastos + 1.000 de créditos)
        $this->assertSame(-3000.0, $liq['a_cobrar']);
    }
}
