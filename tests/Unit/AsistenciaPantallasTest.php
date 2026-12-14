<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Lo que muestran las pantallas de Asistencia (includes/asistencia.php), sin base. */
final class AsistenciaPantallasTest extends TestCase
{
    /** Una semana como la devuelve asis_semana(), con lo que mira asis_situacion_semana(). */
    private static function semana(array $cambios = []): array
    {
        return array_merge(['con_marcas' => true, 'dias_a_revisar' => 0, 'en_curso' => false], $cambios);
    }

    public static function jornadas(): array
    {
        return [
            'sin marcas'   => ['sin_marcas', 'sin_fichar'],
            'adentro'      => ['en_curso', 'trabajando'],
            'ya se fue'    => ['completa', 'salio'],
            'sin salida'   => ['falta_salida', 'revisar'],
            'domingo'      => ['domingo', 'revisar'],
            'desconocido'  => ['otro', 'revisar'],
        ];
    }

    /** @dataProvider jornadas */
    public function test_en_que_esta_hoy_cada_uno(string $estado, string $codigo): void
    {
        $this->assertSame($codigo, asis_situacion_hoy(['estado' => $estado])['codigo']);
    }

    public function test_una_semana_liquidada_se_muestra_liquidada_aunque_este_cerrada_o_tenga_dias_a_revisar(): void
    {
        $situacion = asis_situacion_semana(self::semana(['dias_a_revisar' => 2]), true, true);
        $this->assertSame('liquidada', $situacion['codigo']);
    }

    public function test_la_semana_cerrada_gana_sobre_lo_demas(): void
    {
        $this->assertSame('cerrada', asis_situacion_semana(self::semana(['dias_a_revisar' => 1]), false, true)['codigo']);
    }

    public function test_sin_marcas_no_esta_lista(): void
    {
        $this->assertSame('sin_marcas', asis_situacion_semana(self::semana(['con_marcas' => false]), false, false)['codigo']);
    }

    public function test_los_dias_a_revisar_frenan_y_se_cuentan(): void
    {
        $uno = asis_situacion_semana(self::semana(['dias_a_revisar' => 1, 'en_curso' => true]), false, false);
        $this->assertSame(['codigo' => 'revisar', 'texto' => 'Falta corregir 1 día'], $uno);
        $this->assertSame('Falta corregir 3 días', asis_situacion_semana(self::semana(['dias_a_revisar' => 3]), false, false)['texto']);
    }

    public function test_con_alguien_adentro_todavia_no_esta_lista(): void
    {
        $this->assertSame('en_curso', asis_situacion_semana(self::semana(['en_curso' => true]), false, false)['codigo']);
    }

    public function test_sin_pendientes_esta_lista_para_liquidar(): void
    {
        $this->assertSame('lista', asis_situacion_semana(self::semana(), false, false)['codigo']);
    }

    public static function tiempos(): array
    {
        return [
            'nunca'       => [null, 'nunca'],
            'ya'          => [0, 'recién'],
            'casi 1 min'  => [59, 'recién'],
            '1 min'       => [60, 'hace 1 min'],
            'casi 1 h'    => [3599, 'hace 59 min'],
            '1 h'         => [3600, 'hace 1 h'],
            'casi 1 día'  => [86399, 'hace 23 h'],
            '1 día'       => [86400, 'hace 1 día'],
            '2 días'      => [172800, 'hace 2 días'],
        ];
    }

    /** @dataProvider tiempos */
    public function test_hace_cuanto(?int $segundos, string $texto): void
    {
        $this->assertSame($texto, asis_hace($segundos));
    }

    public function test_las_demoras_largas_se_dicen_en_horas(): void
    {
        $this->assertSame(['6 min', '59 min', '1 h', '1 h 1 min', '7 h 29 min'], array_map('asis_duracion', [6, 59, 60, 61, 449]));
    }

    public function test_la_fecha_corta_lleva_el_dia_incluido_el_domingo(): void
    {
        $this->assertSame('Lunes 14/12', asis_fecha_corta('2026-12-14'));
        $this->assertSame('Sábado 19/12', asis_fecha_corta('2026-12-19'));
        $this->assertSame('Domingo 20/12', asis_fecha_corta('2026-12-20'));
    }

    public function test_a_la_auditoria_no_llega_el_hash_del_pin(): void
    {
        $hash = str_repeat('a', 64);
        $con = asis_empleado_para_auditoria(['id' => 1, 'nombre' => 'Prueba', 'pin_hash' => $hash]);
        $this->assertSame(['id' => 1, 'nombre' => 'Prueba', 'pin' => 'cargado'], $con);
        $this->assertStringNotContainsString($hash, (string)json_encode($con));

        $sin = asis_empleado_para_auditoria(['id' => 2, 'pin_hash' => null]);
        $this->assertSame(['id' => 2, 'pin' => 'sin PIN'], $sin);
    }

    public function test_las_filas_sin_pin_quedan_como_estan(): void
    {
        $this->assertNull(asis_empleado_para_auditoria(null));
        $this->assertSame(['id' => 3, 'nombre' => 'Zona'], asis_empleado_para_auditoria(['id' => 3, 'nombre' => 'Zona']));
    }

    public function test_una_marca_que_tarda_en_llegar_se_senala(): void
    {
        $this->assertNull(asis_texto_demora(null), 'las marcas a mano no tienen demora');
        $this->assertNull(asis_texto_demora(0));
        $this->assertNull(asis_texto_demora(ASIS_DEMORA_AVISO_SEG), 'hasta 5 minutos es normal');
        $this->assertSame('llegó con 5 min de demora', asis_texto_demora(ASIS_DEMORA_AVISO_SEG + 1));
        $this->assertSame('llegó con 2 h 5 min de demora', asis_texto_demora(7500));
        $this->assertSame('llegó con 1 día de demora', asis_texto_demora(86400), 'más de un día se cuenta en días');
        $this->assertSame('llegó con 5 días de demora', asis_texto_demora(500000));
    }
}
