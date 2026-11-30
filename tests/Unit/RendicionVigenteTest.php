<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Una conciliación solo vale mientras la liquidación no cambió. La regla se decide comparando versiones,
 * sin depender de triggers de la base.
 */
final class RendicionVigenteTest extends TestCase
{
    public function test_conciliada_con_la_misma_version_del_cierre_esta_vigente(): void
    {
        $this->assertTrue(rendicion_conciliada_vigente('conciliada', 3, 3));
        $this->assertTrue(rendicion_conciliada_vigente('conciliada', '3', 3));
    }

    public function test_si_el_cierre_cambio_despues_de_conciliar_ya_no_esta_vigente(): void
    {
        $this->assertFalse(rendicion_conciliada_vigente('conciliada', 3, 4));
    }

    public function test_la_marca_menos_uno_de_los_triggers_nunca_coincide_con_una_version_real(): void
    {
        $this->assertFalse(rendicion_conciliada_vigente('conciliada', -1, 0));
        $this->assertFalse(rendicion_conciliada_vigente('conciliada', -1, 7));
    }

    /**
     * @dataProvider estadosNoConciliados
     */
    public function test_solo_el_estado_conciliada_puede_estar_vigente(?string $estado): void
    {
        $this->assertFalse(rendicion_conciliada_vigente($estado, 3, 3));
    }

    /** @return array<string, array{0: ?string}> */
    public function estadosNoConciliados(): array
    {
        return [
            'pendiente' => ['pendiente'],
            'con diferencia' => ['con_diferencia'],
            'sin rendición' => [null],
        ];
    }
}
