<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class JornalTest extends TestCase
{
    /**
     * @dataProvider turnos
     * @param mixed $entrada
     * @param mixed $salida
     */
    public function test_minutos_de_un_turno($entrada, $salida, bool $cruza, ?int $esperado): void
    {
        $this->assertSame($esperado, minutos_turno($entrada, $salida, $cruza));
    }

    public function test_el_turno_maximo_aceptado_es_de_20_horas(): void
    {
        $this->assertSame(20 * 60, MAX_MINUTOS_TURNO);
        $this->assertFalse(minutos_turno('08:00', '04:00', true) > MAX_MINUTOS_TURNO, '20 h justas se aceptan');
        $this->assertTrue(minutos_turno('08:00', '04:01', true) > MAX_MINUTOS_TURNO, '20 h 1 min ya es sospechoso');
        $this->assertFalse(minutos_turno('08:16', '23:25', false) > MAX_MINUTOS_TURNO, 'un turno de 15 h es válido');
    }

    public static function turnos(): array
    {
        return [
            'turno normal'                         => ['08:00', '16:00', false, 480],
            'con segundos, como los guarda MySQL'  => ['08:00:00', '16:30:00', false, 510],
            'sin cero adelante'                    => ['8:15', '12:00', false, 225],
            'turno nocturno marcado'               => ['22:00', '06:00', true, 480],
            'salida anterior sin marcar es error'  => ['22:00', '06:00', false, null],
            'entrada y salida iguales'             => ['09:00', '09:00', false, 0],
            'un minuto'                            => ['00:00', '00:01', false, 1],
            'nocturno de un minuto'                => ['23:59', '00:00', true, 1],
            'día libre (nulos)'                    => [null, null, false, 0],
            'día libre (vacíos)'                   => ['', '', false, 0],
            'falta la salida'                      => ['08:00', null, false, null],
            'falta la entrada'                     => [null, '16:00', false, null],
            'hora fuera de rango'                  => ['25:00', '26:00', false, null],
            'texto que no es una hora'             => ['8am', '16:00', false, null],
            'minutos fuera de rango'               => ['08:60', '16:00', false, null],
        ];
    }

    public function test_cinco_turnos_de_ocho_horas_con_extras_y_descuentos(): void
    {
        $turnos = array_fill(0, 5, ['entrada' => '08:00', 'salida' => '16:00', 'cruza' => false]);

        $liq = liquidar_jornal($turnos, 3500, 10000, 5000);

        $this->assertSame(2400, $liq['minutos']);
        $this->assertSame(40.0, $liq['horas_decimal']);
        $this->assertSame(140000.0, $liq['subtotal']);
        $this->assertSame(145000.0, $liq['total']);
        $this->assertSame(0, $liq['turnos_invalidos']);
    }

    public function test_los_minutos_sueltos_se_pagan_en_proporcion(): void
    {
        $turnos = [['entrada' => '10:00', 'salida' => '11:20', 'cruza' => false]];   // 80 minutos

        $liq = liquidar_jornal($turnos, 3541, 0, 0);

        // 80 / 60 x 3.541 = 4.721,333...
        $this->assertSame(4721.33, $liq['subtotal']);
    }

    public function test_la_mitad_de_un_centavo_sube(): void
    {
        $turnos = [['entrada' => '08:00', 'salida' => '15:30', 'cruza' => false]];   // 7,5 horas

        $liq = liquidar_jornal($turnos, 3541.01, 0, 0);

        // 7,5 x 3.541,01 = 26.557,575
        $this->assertSame(26557.58, $liq['subtotal']);
    }

    public function test_los_turnos_incompletos_no_suman_horas_y_se_cuentan(): void
    {
        $turnos = [
            ['entrada' => '08:00', 'salida' => '12:00', 'cruza' => false],   // 4 h
            ['entrada' => '13:00', 'salida' => null, 'cruza' => false],      // incompleto
            ['entrada' => '22:00', 'salida' => '02:00', 'cruza' => true],    // 4 h nocturnas
            ['entrada' => '18:00', 'salida' => '06:00', 'cruza' => false],   // salida anterior sin marcar
        ];

        $liq = liquidar_jornal($turnos, 3000, 0, 0);

        $this->assertSame(480, $liq['minutos']);
        $this->assertSame(2, $liq['turnos_invalidos']);
        $this->assertSame(24000.0, $liq['total']);
    }

    public function test_una_semana_sin_turnos_paga_solo_los_ajustes(): void
    {
        $liq = liquidar_jornal([], 3500, 2000, 500);

        $this->assertSame(0, $liq['minutos']);
        $this->assertSame(0.0, $liq['subtotal']);
        $this->assertSame(1500.0, $liq['total']);
    }

    public function test_el_total_puede_ser_negativo_si_el_descuento_supera_lo_trabajado(): void
    {
        $turnos = [['entrada' => '08:00', 'salida' => '09:00', 'cruza' => false]];

        $liq = liquidar_jornal($turnos, 3000, 0, 5000);

        $this->assertSame(-2000.0, $liq['total']);
    }

    public function test_sin_la_columna_cruza_medianoche_una_salida_anterior_se_toma_como_nocturna(): void
    {
        // Base anterior a la migración 004: las liquidaciones siempre sumaron 24 h a estas salidas
        $filasViejas = [['hora_entrada' => '22:00:00', 'hora_salida' => '06:00:00']];

        $liq = liquidar_jornal(turnos_desde_detalles($filasViejas), 1000, 0, 0);

        $this->assertSame(480, $liq['minutos']);
    }

    public function test_con_la_columna_cruza_medianoche_se_respeta_la_marca(): void
    {
        $filas = [
            ['hora_entrada' => '22:00:00', 'hora_salida' => '06:00:00', 'cruza_medianoche' => 1],
            ['hora_entrada' => '22:00:00', 'hora_salida' => '06:00:00', 'cruza_medianoche' => 0],
        ];

        $liq = liquidar_jornal(turnos_desde_detalles($filas), 1000, 0, 0);

        $this->assertSame(480, $liq['minutos']);
        $this->assertSame(1, $liq['turnos_invalidos']);
    }

    /**
     * @dataProvider horas
     * @param mixed $hora
     */
    public function test_hora_a_minutos(?int $esperado, $hora): void
    {
        $this->assertSame($esperado, hora_a_minutos($hora));
    }

    public static function horas(): array
    {
        return [
            'medianoche'          => [0, '00:00'],
            'con segundos'        => [750, '12:30:45'],
            'última hora del día' => [1439, '23:59'],
            'hora 24'             => [null, '24:00'],
            'sin dos puntos'      => [null, '1230'],
            'nulo'                => [null, null],
            'no es texto'         => [null, 1230],
        ];
    }
}
