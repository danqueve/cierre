<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FaseTresTest extends TestCase
{
    public function test_motivo_de_cierre_recorta_espacios_y_acepta_longitud_valida(): void
    {
        $this->assertSame('motivo valido', validar_motivo_cierre('  motivo valido  '));
    }

    public function test_motivo_de_cierre_rechaza_texto_menor_a_diez_caracteres(): void
    {
        $this->expectException(InvalidArgumentException::class);
        validar_motivo_cierre('corto');
    }

    public function test_motivo_de_cierre_rechaza_texto_mayor_a_doscientos_cincuenta_y_cinco(): void
    {
        $this->expectException(InvalidArgumentException::class);
        validar_motivo_cierre(str_repeat('x', 256));
    }

    public function test_fecha_de_cierre_debe_ser_un_lunes_valido(): void
    {
        $this->assertSame('2026-06-08', validar_lunes_semana('2026-06-08'));
        $this->expectException(InvalidArgumentException::class);
        validar_lunes_semana('2026-06-09');
    }

    public function test_fecha_invalida_no_se_acepta_como_inicio_de_semana(): void
    {
        $this->expectException(InvalidArgumentException::class);
        validar_lunes_semana('2026-02-30');
    }
}
