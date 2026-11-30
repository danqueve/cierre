<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FechasTest extends TestCase
{
    /** @dataProvider diasDeUnaSemana */
    public function test_todos_los_dias_de_la_semana_devuelven_su_lunes(string $fecha, string $lunes): void
    {
        $this->assertSame($lunes, semana_lunes($fecha));
    }

    public static function diasDeUnaSemana(): array
    {
        // Semana del lunes 23/11/2026 al domingo 29/11/2026
        return [
            'lunes'                      => ['2026-11-23', '2026-11-23'],
            'martes'                     => ['2026-11-24', '2026-11-23'],
            'miércoles'                  => ['2026-11-25', '2026-11-23'],
            'jueves'                     => ['2026-11-26', '2026-11-23'],
            'viernes'                    => ['2026-11-27', '2026-11-23'],
            'sábado'                     => ['2026-11-28', '2026-11-23'],
            'domingo (cierra la semana)' => ['2026-11-29', '2026-11-23'],
            'el lunes siguiente'         => ['2026-11-30', '2026-11-30'],
            'cruce de año'               => ['2026-01-03', '2025-12-29'],
            'primero de enero'           => ['2026-01-01', '2025-12-29'],
            'año bisiesto'               => ['2028-02-29', '2028-02-28'],
        ];
    }

    public function test_un_cobro_cargado_con_la_fecha_del_viernes_cae_en_la_semana_de_su_lunes(): void
    {
        // El caso que generaba cierres sueltos: se cargaba el viernes como si fuera el inicio de la semana
        $lunes = semana_lunes('2026-11-27');
        $fecha = fecha_de_dia($lunes, 'VIERNES');

        $this->assertSame('2026-11-23', $lunes);
        $this->assertSame('2026-11-27', $fecha);
    }

    /** @dataProvider diasConFecha */
    public function test_fecha_de_dia_suma_la_posicion_del_dia_al_lunes(string $dia, string $esperada): void
    {
        $this->assertSame($esperada, fecha_de_dia('2026-11-23', $dia));
    }

    public static function diasConFecha(): array
    {
        return [
            ['LUNES', '2026-11-23'],
            ['MARTES', '2026-11-24'],
            ['MIERCOLES', '2026-11-25'],
            ['JUEVES', '2026-11-26'],
            ['VIERNES', '2026-11-27'],
            ['SABADO', '2026-11-28'],
        ];
    }

    public function test_fecha_de_dia_acepta_cualquier_fecha_de_la_semana(): void
    {
        $this->assertSame('2026-11-27', fecha_de_dia('2026-11-26', 'VIERNES'));
    }

    public function test_un_dia_inexistente_es_un_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        fecha_de_dia('2026-11-23', 'DOMINGO');
    }

    /** @dataProvider fechasYSusDias */
    public function test_dia_de_fecha_devuelve_el_dia_o_null_si_es_domingo(string $fecha, ?string $dia): void
    {
        $this->assertSame($dia, dia_de_fecha($fecha));
    }

    public static function fechasYSusDias(): array
    {
        return [
            ['2026-11-23', 'LUNES'],
            ['2026-11-25', 'MIERCOLES'],
            ['2026-11-28', 'SABADO'],
            'el domingo no se cobra ni se trabaja' => ['2026-11-29', null],
        ];
    }

    /** @dataProvider fechasParaValidar */
    public function test_fecha_valida_solo_acepta_fechas_reales_en_formato_iso(string $fecha, bool $esperado): void
    {
        $this->assertSame($esperado, fecha_valida($fecha));
    }

    public static function fechasParaValidar(): array
    {
        return [
            'fecha real'               => ['2026-11-23', true],
            'bisiesto'                 => ['2028-02-29', true],
            'no bisiesto'              => ['2026-02-29', false],
            'día 30 de febrero'        => ['2026-02-30', false],
            'mes 13'                   => ['2026-13-01', false],
            'sin ceros'                => ['2026-1-1', false],
            'vacía'                    => ['', false],
            'con hora'                 => ['2026-11-23 10:00', false],
            'fecha en formato latino'  => ['23/11/2026', false],
            'fecha nula de MySQL'      => ['0000-00-00', false],
        ];
    }

    public function test_una_fecha_invalida_lanza_excepcion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        semana_lunes('2026-02-30');
    }

    /** @dataProvider sumasDeDias */
    public function test_sumar_dias_cruza_meses_y_anios(string $fecha, int $dias, string $esperada): void
    {
        $this->assertSame($esperada, sumar_dias($fecha, $dias));
    }

    public static function sumasDeDias(): array
    {
        return [
            'dentro del mes'    => ['2026-11-23', 5, '2026-11-28'],
            'cruza de mes'      => ['2026-11-28', 5, '2026-12-03'],
            'cruza de año'      => ['2026-12-30', 3, '2027-01-02'],
            'resta'             => ['2026-03-02', -3, '2026-02-27'],
            'cero'              => ['2026-11-23', 0, '2026-11-23'],
            'febrero bisiesto'  => ['2028-02-28', 1, '2028-02-29'],
        ];
    }
}
