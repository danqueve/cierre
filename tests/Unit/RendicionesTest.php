<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RendicionesTest extends TestCase
{
    public function test_valida_importes_no_negativos_con_hasta_dos_decimales(): void
    {
        $this->assertSame(1234.5, validar_importe_rendicion('1234.50', 'Efectivo'));
        $this->assertSame(0.0, validar_importe_rendicion('0', 'Efectivo'));
    }

    /**
     * @dataProvider importesInvalidos
     */
    public function test_rechaza_importes_fuera_del_formato_permitido(string $importe): void
    {
        $this->expectException(InvalidArgumentException::class);
        validar_importe_rendicion($importe, 'Efectivo');
    }

    public static function importesInvalidos(): array
    {
        return [
            'negativo' => ['-1.00'],
            'tres decimales' => ['1.001'],
            'formato exponencial' => ['1e3'],
            'fuera de rango' => ['100000000'],
        ];
    }

    public function test_calcula_efectivo_y_transferencias_esperados_por_separado(): void
    {
        $resumen = resumen_rendicion_cierre(
            [
                'saldo_favor' => 100,
                'descuento_creditos' => 20,
                'porcentaje_comision' => 10,
            ],
            [
                ['efectivo' => 1000, 'transferencia' => 500, 'gasto_monto' => 0],
            ]
        );

        $this->assertSame(770.0, $resumen['esperado_efectivo']);
        $this->assertSame(500.0, $resumen['esperado_transferencias']);
        $this->assertSame(0.0, $resumen['empresa_debe']);
    }

    public function test_identifica_cuando_la_empresa_debe_al_cobrador(): void
    {
        $resumen = resumen_rendicion_cierre(
            ['saldo_favor' => 100, 'descuento_creditos' => 0, 'porcentaje_comision' => 10],
            [['efectivo' => 100, 'transferencia' => 0]]
        );

        $this->assertSame(-10.0, $resumen['esperado_efectivo']);
        $this->assertSame(10.0, $resumen['empresa_debe']);
    }

    public function test_estado_con_diferencia_solo_se_concilia_por_la_accion_explicita(): void
    {
        $conDiferencia = conciliar_rendicion(90, 100, 100, 100);

        $this->assertSame('con_diferencia', calcular_estado_rendicion($conDiferencia, false));
        $this->assertSame('conciliada', calcular_estado_rendicion($conDiferencia, true));
    }
}
