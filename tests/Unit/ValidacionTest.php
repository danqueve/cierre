<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ValidacionTest extends TestCase
{
    /**
     * @dataProvider importesValidos
     * @param mixed $valor
     */
    public function test_importes_validos(string $etiqueta, $valor, float $esperado): void
    {
        $errores = [];

        $resultado = validar_importe($valor, $etiqueta, $errores);

        $this->assertSame($esperado, $resultado);
        $this->assertSame([], $errores);
    }

    public static function importesValidos(): array
    {
        return [
            'vacío es cero'                   => ['El efectivo', '', 0.0],
            'nulo es cero'                    => ['El efectivo', null, 0.0],
            'solo espacios es cero'           => ['El efectivo', '   ', 0.0],
            'entero'                          => ['El efectivo', '150000', 150000.0],
            'con decimales'                   => ['El efectivo', '1234.5', 1234.5],
            'redondea a centavos'             => ['El efectivo', '10.005', 10.01],
            'cero'                            => ['El efectivo', '0', 0.0],
            'el máximo permitido'             => ['El efectivo', '99999999.99', 99999999.99],
        ];
    }

    /**
     * @dataProvider importesInvalidos
     * @param mixed $valor
     */
    public function test_importes_invalidos_suman_un_error_y_valen_cero(string $esperadoEnMensaje, $valor): void
    {
        $errores = [];

        $resultado = validar_importe($valor, 'El gasto', $errores);

        $this->assertSame(0.0, $resultado);
        $this->assertCount(1, $errores);
        $this->assertStringContainsString($esperadoEnMensaje, $errores[0]);
    }

    public static function importesInvalidos(): array
    {
        return [
            'texto'              => ['no es un número', 'abc'],
            'negativo'           => ['negativo', '-5'],
            'demasiado grande'   => ['demasiado grande', '100000000'],
            'desborda a infinito' => ['número válido', '1e999'],
            'la palabra INF'     => ['no es un número', 'INF'],
            'coma decimal'       => ['no es un número', '12,5'],
        ];
    }

    public function test_porcentaje_vacio_usa_el_valor_por_defecto(): void
    {
        $errores = [];

        $this->assertSame(6.0, validar_porcentaje('', 'El %', $errores));
        $this->assertSame(7.5, validar_porcentaje('', 'El %', $errores, 7.5));
        $this->assertSame([], $errores);
    }

    /** @dataProvider porcentajesInvalidos */
    public function test_porcentaje_fuera_de_rango_es_un_error(string $valor): void
    {
        $errores = [];

        $resultado = validar_porcentaje($valor, 'El %', $errores);

        $this->assertSame(COMISION_DEFAULT, $resultado);
        $this->assertCount(1, $errores);
    }

    public static function porcentajesInvalidos(): array
    {
        return [['-1'], ['100.01'], ['abc'], ['1e9']];
    }

    public function test_porcentaje_valido_se_redondea(): void
    {
        $errores = [];

        $this->assertSame(6.35, validar_porcentaje('6.349', 'El %', $errores));
        $this->assertSame(100.0, validar_porcentaje('100', 'El %', $errores));
        $this->assertSame(0.0, validar_porcentaje('0', 'El %', $errores));
        $this->assertSame([], $errores);
    }

    /**
     * @dataProvider horasParaGuardar
     * @param mixed $valor
     */
    public function test_horas_se_normalizan_para_guardar($valor, ?string $esperado): void
    {
        $errores = [];

        $this->assertSame($esperado, validar_hora($valor, 'La entrada', $errores));
        $this->assertSame([], $errores);
    }

    public static function horasParaGuardar(): array
    {
        return [
            'con cero'         => ['08:30', '08:30:00'],
            'sin cero'         => ['8:30', '08:30:00'],
            'con segundos'     => ['08:30:15', '08:30:00'],
            'medianoche'       => ['00:00', '00:00:00'],
            'vacía'            => ['', null],
            'nula'             => [null, null],
        ];
    }

    public function test_una_hora_invalida_es_un_error(): void
    {
        $errores = [];

        $resultado = validar_hora('25:00', 'La salida del lunes', $errores);

        $this->assertNull($resultado);
        $this->assertSame(['La salida del lunes no es una hora válida.'], $errores);
    }

    public function test_fecha_de_carga_valida(): void
    {
        $errores = [];

        $this->assertSame('2026-11-23', validar_fecha_carga('2026-11-23', 'La fecha', $errores, '2026-11-30'));
        $this->assertSame('2026-11-30', validar_fecha_carga('2026-11-30', 'La fecha', $errores, '2026-11-30'));
        $this->assertSame([], $errores);
    }

    /** @dataProvider fechasDeCargaInvalidas */
    public function test_fecha_de_carga_invalida(string $valor, string $mensaje): void
    {
        $errores = [];

        $resultado = validar_fecha_carga($valor, 'La fecha', $errores, '2026-11-30');

        $this->assertNull($resultado);
        $this->assertStringContainsString($mensaje, $errores[0]);
    }

    public static function fechasDeCargaInvalidas(): array
    {
        return [
            'vacía'            => ['', 'no es una fecha válida'],
            'no existe'        => ['2026-02-30', 'no es una fecha válida'],
            'formato latino'   => ['23/11/2026', 'no es una fecha válida'],
            'futura'           => ['2026-12-01', 'futura'],
            'muy vieja'        => ['2023-12-31', 'anterior al 01/01/2024'],
            'fecha nula MySQL' => ['0000-00-00', 'no es una fecha válida'],
        ];
    }

    public function test_validar_dia_solo_acepta_dias_de_cobro(): void
    {
        $this->assertSame('MIERCOLES', validar_dia('MIERCOLES'));
        $this->assertNull(validar_dia('DOMINGO'));
        $this->assertNull(validar_dia('lunes'));
        $this->assertNull(validar_dia(''));
        $this->assertNull(validar_dia(null));
    }

    public function test_el_concepto_es_obligatorio_si_hay_importe(): void
    {
        $errores = [];

        exigir_concepto(0.0, '', 'el gasto del lunes', $errores);
        exigir_concepto(500.0, 'Nafta', 'el gasto del martes', $errores);
        exigir_concepto(500.0, '', 'el gasto del jueves', $errores);

        $this->assertSame(['Falta el concepto de el gasto del jueves.'], $errores);
    }

    public function test_limpiar_texto_recorta_y_saca_caracteres_de_control(): void
    {
        $this->assertSame('Nafta camioneta', limpiar_texto("  Nafta \t camioneta\n "));
        $this->assertSame('ab', limpiar_texto("a\x00b"));
        $this->assertSame(5, mb_strlen(limpiar_texto('áéíóúñ', 5)));
        $this->assertSame('', limpiar_texto(null));
    }

    /** @dataProvider textosConEmojis */
    public function test_limpiar_texto_quita_los_caracteres_de_4_bytes(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, limpiar_texto($entrada));
        $this->assertSame(0, preg_match('/[\x{10000}-\x{10FFFF}]/u', limpiar_texto($entrada)), 'nada de 4 bytes debe llegar a la base');
    }

    public static function textosConEmojis(): array
    {
        return [
            'emoji al final'          => ['nafta 🚗', 'nafta'],
            'emoji en el medio'       => ['peaje 💸 ruta 9', 'peaje ruta 9'],
            'solo emojis'             => ['👍👍', ''],
            'emoji y acentos'         => ['Reparación ñandú ✓ 😀', 'Reparación ñandú ✓'],
            'símbolos del plano base' => ['Gasto € ½ ✓ ©', 'Gasto € ½ ✓ ©'],
            'texto común'             => ['Nafta camioneta', 'Nafta camioneta'],
        ];
    }
}
