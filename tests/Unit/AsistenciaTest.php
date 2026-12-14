<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Reglas de las horas fichadas (includes/asistencia.php): entrada = primera marca, salida = última,
 * se paga todo lo fichado, tolerancia solo en la entrada, lunes a sábado.
 */
final class AsistenciaTest extends TestCase
{
    private const LUNES = '2026-12-07';
    private const HOY   = '2026-12-14';   // un lunes posterior: todos los días de LUNES están en el pasado

    private function cfg(int $tolerancia = 5): array
    {
        return ['hora_entrada' => '08:00', 'hora_salida' => '17:00', 'tolerancia_min' => $tolerancia];
    }

    /** @param string[] $horas 'HH:MM' o 'HH:MM:SS' */
    private function dia(string $fecha, array $horas, ?array $cfg = null, string $hoy = self::HOY): array
    {
        return asis_jornada($fecha, array_map(fn($h) => $fecha . ' ' . (strlen($h) === 5 ? $h . ':00' : $h), $horas), $cfg ?? $this->cfg(), $hoy);
    }

    // ── Una jornada ──────────────────────────────────────────────────────────

    public function test_jornada_normal_de_ocho_a_diecisiete_son_nueve_horas(): void
    {
        $j = $this->dia('2026-12-07', ['08:00:10', '17:00:30']);

        $this->assertSame('completa', $j['estado']);
        $this->assertSame('LUNES', $j['dia']);
        $this->assertSame('08:00:00', $j['entrada']);
        $this->assertSame('17:00:00', $j['salida']);
        $this->assertSame(540, $j['minutos']);
        $this->assertSame(0, $j['tardanza']);
        $this->assertFalse($j['tolerancia']);
        $this->assertSame([], $j['avisos']);
        $this->assertFalse($j['a_revisar']);
    }

    public function test_se_paga_todo_lo_fichado_antes_de_la_entrada_y_despues_de_la_salida(): void
    {
        $j = $this->dia('2026-12-07', ['07:40', '17:30']);

        $this->assertSame('07:40:00', $j['entrada']);
        $this->assertSame('17:30:00', $j['salida']);
        $this->assertSame(590, $j['minutos']);
        $this->assertSame(0, $j['tardanza']);
    }

    public function test_dentro_de_la_tolerancia_se_cuenta_desde_la_hora_de_entrada(): void
    {
        $j = $this->dia('2026-12-07', ['08:04', '17:00']);

        $this->assertSame('08:00:00', $j['entrada']);
        $this->assertSame('08:04', $j['entrada_real']);
        $this->assertTrue($j['tolerancia']);
        $this->assertSame(0, $j['tardanza']);
        $this->assertSame(540, $j['minutos']);
    }

    public function test_la_tolerancia_llega_hasta_las_ocho_y_cinco_cincuenta_y_nueve(): void
    {
        $dentro = $this->dia('2026-12-07', ['08:05:59', '17:00']);
        $this->assertTrue($dentro['tolerancia']);
        $this->assertSame(0, $dentro['tardanza']);
        $this->assertSame(540, $dentro['minutos']);

        $fuera = $this->dia('2026-12-07', ['08:06:00', '17:00']);
        $this->assertFalse($fuera['tolerancia']);
        $this->assertSame(6, $fuera['tardanza']);
        $this->assertSame('08:06:00', $fuera['entrada']);
        $this->assertSame(534, $fuera['minutos']);
        $this->assertContains('tardanza', $fuera['avisos']);
        $this->assertFalse($fuera['a_revisar'], 'llegar tarde no impide liquidar');
    }

    public function test_la_tolerancia_no_alcanza_a_la_salida(): void
    {
        $j = $this->dia('2026-12-07', ['08:00', '16:58']);

        $this->assertSame(538, $j['minutos']);
    }

    public function test_con_tolerancia_cero_cualquier_minuto_tarde_cuenta(): void
    {
        $j = $this->dia('2026-12-07', ['08:01', '17:00'], $this->cfg(0));

        $this->assertSame(1, $j['tardanza']);
        $this->assertSame(539, $j['minutos']);
    }

    public function test_la_entrada_es_la_primera_marca_y_la_salida_la_ultima_aunque_vengan_desordenadas(): void
    {
        $j = $this->dia('2026-12-07', ['17:02', '08:00', '12:05', '13:10']);

        $this->assertSame(['08:00', '12:05', '13:10', '17:02'], $j['marcas']);
        $this->assertSame('08:00:00', $j['entrada']);
        $this->assertSame('17:02:00', $j['salida']);
        $this->assertSame(542, $j['minutos'], 'las del medio no restan: es una sola jornada');
        $this->assertSame(2, $j['marcas_de_mas']);
        $this->assertContains('marca_de_mas', $j['avisos']);
        $this->assertFalse($j['a_revisar']);
    }

    public function test_sin_marcas_el_dia_esta_vacio(): void
    {
        $j = $this->dia('2026-12-08', []);

        $this->assertSame('sin_marcas', $j['estado']);
        $this->assertSame(0, $j['minutos']);
        $this->assertSame([], $j['avisos']);
        $this->assertFalse($j['a_revisar']);
        $this->assertNull($j['entrada']);
    }

    public function test_con_una_sola_marca_en_un_dia_pasado_falta_la_salida_y_hay_que_revisar(): void
    {
        $j = $this->dia('2026-12-07', ['08:00']);

        $this->assertSame('falta_salida', $j['estado']);
        $this->assertSame(0, $j['minutos']);
        $this->assertNull($j['salida']);
        $this->assertSame('08:00:00', $j['entrada']);
        $this->assertSame(['falta_salida'], $j['avisos']);
        $this->assertTrue($j['a_revisar']);
    }

    public function test_con_una_sola_marca_hoy_el_dia_esta_en_curso_y_no_es_un_error(): void
    {
        $j = $this->dia('2026-12-14', ['08:10'], null, '2026-12-14');

        $this->assertSame('en_curso', $j['estado']);
        $this->assertFalse($j['a_revisar']);
        $this->assertSame(10, $j['tardanza'], 'la tardanza se ve apenas llega');
        $this->assertSame(['tardanza'], $j['avisos']);
    }

    public function test_dos_toques_a_menos_de_dos_minutos_son_el_mismo_toque_y_no_dan_una_jornada_de_cero_horas(): void
    {
        $j = $this->dia('2026-12-07', ['08:00:05', '08:01:30']);

        $this->assertSame('falta_salida', $j['estado']);
        $this->assertSame(0, $j['minutos']);
        $this->assertTrue($j['a_revisar']);
        $this->assertSame(1, $j['marcas_de_mas']);

        $conSalida = $this->dia('2026-12-07', ['08:00', '08:01', '17:00']);
        $this->assertSame('completa', $conSalida['estado']);
        $this->assertSame(540, $conSalida['minutos']);
    }

    public function test_con_dos_minutos_justos_entre_las_marcas_ya_son_dos_toques_distintos(): void
    {
        $uno = $this->dia('2026-12-07', ['08:00', '08:01']);
        $this->assertSame('falta_salida', $uno['estado']);

        $dos = $this->dia('2026-12-07', ['08:00', '08:02']);
        $this->assertSame('completa', $dos['estado']);
        $this->assertSame(2, $dos['minutos']);
        $this->assertContains('jornada_corta', $dos['avisos']);
    }

    public function test_una_jornada_de_menos_de_una_hora_se_avisa_pero_no_impide_liquidar(): void
    {
        $corta = $this->dia('2026-12-07', ['08:00', '08:45']);
        $this->assertSame(45, $corta['minutos']);
        $this->assertContains('jornada_corta', $corta['avisos']);
        $this->assertFalse($corta['a_revisar']);

        $justa = $this->dia('2026-12-07', ['08:00', '09:00']);
        $this->assertNotContains('jornada_corta', $justa['avisos']);
    }

    public function test_una_jornada_de_mas_de_veinte_horas_pide_revision(): void
    {
        $limite = $this->dia('2026-12-07', ['00:00', '20:00']);
        $this->assertSame(1200, $limite['minutos']);
        $this->assertNotContains('jornada_larga', $limite['avisos'], '20 horas justas todavía es válido');

        $larga = $this->dia('2026-12-07', ['00:00', '20:01']);
        $this->assertContains('jornada_larga', $larga['avisos']);
        $this->assertTrue($larga['a_revisar']);
    }

    public function test_las_marcas_de_un_domingo_no_se_pagan_y_piden_revision(): void
    {
        $j = $this->dia('2026-12-13', ['09:00', '13:00']);

        $this->assertNull($j['dia']);
        $this->assertSame('domingo', $j['estado']);
        $this->assertSame(0, $j['minutos']);
        $this->assertSame(['domingo'], $j['avisos']);
        $this->assertTrue($j['a_revisar']);
    }

    public function test_las_marcas_de_otra_fecha_se_ignoran(): void
    {
        $j = asis_jornada('2026-12-07', ['2026-12-08 08:00:00', '2026-12-08 17:00:00'], $this->cfg(), self::HOY);

        $this->assertSame('sin_marcas', $j['estado']);
    }

    public function test_el_horario_configurado_cambia_la_tolerancia(): void
    {
        $cfg = ['hora_entrada' => '07:30', 'hora_salida' => '16:00', 'tolerancia_min' => 10];
        $j = $this->dia('2026-12-07', ['07:38', '16:00'], $cfg);

        $this->assertSame('07:30:00', $j['entrada']);
        $this->assertTrue($j['tolerancia']);
        $this->assertSame(510, $j['minutos']);
    }

    // ── Una semana ───────────────────────────────────────────────────────────

    /** @return array<string, string[]> */
    private function semanaCompleta(): array
    {
        $m = [];
        foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'] as $f) {
            $m[$f] = [$f . ' 08:00:00', $f . ' 17:00:00'];
        }
        $m['2026-12-12'] = ['2026-12-12 08:00:00', '2026-12-12 13:00:00'];
        return $m;
    }

    public function test_la_semana_suma_las_jornadas_de_lunes_a_sabado(): void
    {
        $s = asis_semana(self::LUNES, $this->semanaCompleta(), $this->cfg(), self::HOY);

        $this->assertSame(5 * 540 + 300, $s['minutos']);
        $this->assertSame(6, $s['dias_trabajados']);
        $this->assertCount(6, $s['dias'], 'sin marcas el domingo no figura');
        $this->assertSame(0, $s['dias_a_revisar']);
        $this->assertTrue($s['lista']);
        $this->assertTrue($s['con_marcas']);
    }

    public function test_una_semana_sin_marcas_no_esta_lista(): void
    {
        $s = asis_semana(self::LUNES, [], $this->cfg(), self::HOY);

        $this->assertFalse($s['con_marcas']);
        $this->assertFalse($s['lista']);
        $this->assertSame(0, $s['minutos']);
    }

    public function test_un_dia_sin_salida_deja_la_semana_sin_liquidar_y_suma_solo_los_dias_completos(): void
    {
        $m = $this->semanaCompleta();
        $m['2026-12-10'] = ['2026-12-10 08:00:00'];
        $s = asis_semana(self::LUNES, $m, $this->cfg(), self::HOY);

        $this->assertSame(4 * 540 + 300, $s['minutos'], 'el jueves sin salida no suma');
        $this->assertSame(5, $s['dias_trabajados']);
        $this->assertSame(1, $s['dias_a_revisar']);
        $this->assertFalse($s['lista']);
    }

    public function test_un_domingo_con_marcas_aparece_y_bloquea(): void
    {
        $m = $this->semanaCompleta();
        $m['2026-12-13'] = ['2026-12-13 09:00:00', '2026-12-13 12:00:00'];
        $s = asis_semana(self::LUNES, $m, $this->cfg(), self::HOY);

        $this->assertCount(7, $s['dias']);
        $this->assertSame(5 * 540 + 300, $s['minutos'], 'el domingo no se paga');
        $this->assertSame(1, $s['dias_a_revisar']);
        $this->assertFalse($s['lista']);
    }

    public function test_hoy_con_una_marca_la_semana_esta_en_curso_y_todavia_no_se_puede_liquidar(): void
    {
        $m = ['2026-12-07' => ['2026-12-07 08:00:00', '2026-12-07 17:00:00'], '2026-12-08' => ['2026-12-08 08:02:00']];
        $s = asis_semana(self::LUNES, $m, $this->cfg(), '2026-12-08');

        $this->assertTrue($s['en_curso']);
        $this->assertSame(0, $s['dias_a_revisar']);
        $this->assertFalse($s['lista']);
    }

    public function test_las_tardanzas_de_la_semana_se_cuentan(): void
    {
        $m = $this->semanaCompleta();
        $m['2026-12-08'] = ['2026-12-08 08:20:00', '2026-12-08 17:00:00'];
        $m['2026-12-09'] = ['2026-12-09 08:06:00', '2026-12-09 17:00:00'];
        $s = asis_semana(self::LUNES, $m, $this->cfg(), self::HOY);

        $this->assertSame(2, $s['tardanzas']);
        $this->assertSame(26, $s['min_tardanza']);
        $this->assertTrue($s['lista']);
    }

    public function test_la_semana_exige_un_lunes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        asis_semana('2026-12-08', [], $this->cfg(), self::HOY);
    }

    // ── Pasaje a la liquidación ──────────────────────────────────────────────

    public function test_los_detalles_solo_traen_los_dias_completos_en_el_formato_de_la_liquidacion(): void
    {
        $m = $this->semanaCompleta();
        $m['2026-12-09'] = ['2026-12-09 08:03:00'];                 // falta la salida: no entra
        $m['2026-12-13'] = ['2026-12-13 09:00:00', '2026-12-13 12:00:00'];   // domingo: no entra
        $d = asis_a_detalles(asis_semana(self::LUNES, $m, $this->cfg(), self::HOY));

        $this->assertSame(['LUNES', 'MARTES', 'JUEVES', 'VIERNES', 'SABADO'], array_keys($d));
        $this->assertSame(['entrada' => '08:00:00', 'salida' => '17:00:00', 'cruza' => false], $d['LUNES']);
        $this->assertSame(['entrada' => '08:00:00', 'salida' => '13:00:00', 'cruza' => false], $d['SABADO']);
    }

    public function test_la_entrada_que_va_a_la_liquidacion_ya_trae_la_tolerancia(): void
    {
        $m = ['2026-12-07' => ['2026-12-07 08:04:40', '2026-12-07 17:10:00']];
        $d = asis_a_detalles(asis_semana(self::LUNES, $m, $this->cfg(), self::HOY));

        $this->assertSame('08:00:00', $d['LUNES']['entrada']);
        $this->assertSame('17:10:00', $d['LUNES']['salida']);
    }

    public function test_las_horas_de_asistencia_coinciden_con_las_que_calcula_liquidar_jornal(): void
    {
        $m = $this->semanaCompleta();
        $m['2026-12-08'] = ['2026-12-08 07:45:00', '2026-12-08 18:20:00'];
        $m['2026-12-09'] = ['2026-12-09 08:30:00', '2026-12-09 12:00:00'];
        $semana = asis_semana(self::LUNES, $m, $this->cfg(), self::HOY);

        $liq = liquidar_jornal(array_values(asis_a_detalles($semana)), 3500, 1000, 500);

        $this->assertSame($semana['minutos'], $liq['minutos'], 'la liquidación suma las mismas horas que la pantalla de asistencia');
        $this->assertSame(0, $liq['turnos_invalidos']);
        $this->assertSame(redondear($semana['minutos'] / 60 * 3500 + 1000 - 500), $liq['total']);
    }

    // ── Configuración ────────────────────────────────────────────────────────

    public function test_la_configuracion_usa_los_valores_por_defecto_si_falta_algo(): void
    {
        $this->assertSame(['hora_entrada' => '08:00', 'hora_salida' => '17:00', 'tolerancia_min' => 5], asis_config_normalizar([]));
        $this->assertSame(
            ['hora_entrada' => '07:30', 'hora_salida' => '16:00', 'tolerancia_min' => 10],
            asis_config_normalizar(['hora_entrada' => '7:30', 'hora_salida' => '16:00:00', 'tolerancia_min' => '10'])
        );
    }

    public function test_una_configuracion_corrupta_vuelve_a_los_valores_por_defecto(): void
    {
        $cfg = asis_config_normalizar(['hora_entrada' => 'mañana', 'hora_salida' => '07:00', 'tolerancia_min' => '999']);
        $this->assertSame(ASIS_CONFIG_DEFECTO, $cfg);

        $cfg = asis_config_normalizar(['hora_entrada' => '18:00', 'hora_salida' => '17:00', 'tolerancia_min' => '-3']);
        $this->assertSame(ASIS_CONFIG_DEFECTO, $cfg, 'una salida anterior a la entrada no es válida');
    }

    public function test_validar_la_configuracion_de_ajustes(): void
    {
        $e = [];
        $this->assertSame(
            ['hora_entrada' => '08:30', 'hora_salida' => '17:30', 'tolerancia_min' => 15],
            asis_validar_config('08:30', '17:30', '15', $e)
        );
        $this->assertSame([], $e);

        foreach ([['25:00', '17:00', '5'], ['08:00', '07:00', '5'], ['08:00', '08:00', '5'], ['08:00', '17:00', '61'], ['08:00', '17:00', 'x'], ['08:00', '17:00', '-1']] as [$a, $b, $c]) {
            $e = [];
            $this->assertNull(asis_validar_config($a, $b, $c, $e), "$a $b $c");
            $this->assertNotEmpty($e);
        }
    }

    // ── PIN ──────────────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function pinesValidos(): array
    {
        return ['común' => ['48215'], 'con ceros' => ['00731'], 'casi secuencia' => ['12346'], 'dos repetidos' => ['11223']];
    }

    /** @dataProvider pinesValidos */
    public function test_pines_validos(string $pin): void
    {
        $e = [];
        $this->assertSame($pin, asis_validar_pin($pin, $e));
        $this->assertSame([], $e);
    }

    /** @return array<string, array{mixed}> */
    public static function pinesInvalidos(): array
    {
        return [
            'cuatro dígitos' => ['1234'], 'seis dígitos' => ['482151'], 'vacío' => [''], 'null' => [null],
            'letras' => ['48a15'], 'con espacio adentro' => ['48 15'],
            'todos iguales' => ['00000'], 'iguales 7' => ['77777'],
            'sube' => ['12345'], 'sube desde cero' => ['01234'], 'sube con vuelta' => ['67890'], 'sube con vuelta 2' => ['89012'],
            'baja' => ['54321'], 'baja hasta cero' => ['43210'], 'baja con vuelta' => ['21098'],
            'alterna' => ['12121'], 'alterna con ceros' => ['01010'],
        ];
    }

    /** @dataProvider pinesInvalidos */
    public function test_pines_invalidos(mixed $pin): void
    {
        $e = [];
        $this->assertNull(asis_validar_pin($pin, $e));
        $this->assertCount(1, $e);
    }

    public function test_el_pin_se_normaliza_sin_espacios_en_los_bordes(): void
    {
        $e = [];
        $this->assertSame('48215', asis_validar_pin(' 48215 ', $e));
    }

    public function test_hash_del_pin_es_sha256_de_sal_dos_puntos_pin(): void
    {
        // Mismo valor que calcula la tablet con crypto.subtle.digest('SHA-256', 'sal:pin')
        $this->assertSame(
            'e51016e700a0f187d02923eb67198bcee90093e8ed519b1848a348bb0a57b642',
            asis_pin_hash('13579', 'sal-de-prueba-0123456789')
        );
        $this->assertNotSame(asis_pin_hash('13579', 'sal-de-prueba-0123456789'), asis_pin_hash('13580', 'sal-de-prueba-0123456789'));
        $this->assertNotSame(asis_pin_hash('13579', 'otra-sal'), asis_pin_hash('13579', 'sal-de-prueba-0123456789'));
    }

    // ── Marca cargada a mano ─────────────────────────────────────────────────

    public function test_una_marca_manual_valida(): void
    {
        $e = [];
        $r = asis_validar_marca_manual('2026-12-07', '17:05', '  Se olvidó de fichar la salida  ', '2026-12-14 10:00:00', $e);

        $this->assertSame(['momento' => '2026-12-07 17:05:00', 'motivo' => 'Se olvidó de fichar la salida'], $r);
        $this->assertSame([], $e);
    }

    /** @return array<string, array{mixed, mixed, mixed, string}> */
    public static function marcasManualesInvalidas(): array
    {
        return [
            'fecha mala'        => ['2026-13-40', '08:00', 'motivo válido', 'fecha'],
            'fecha vacía'       => ['', '08:00', 'motivo válido', 'fecha'],
            'antes del 2024'    => ['2023-12-29', '08:00', 'motivo válido', 'anterior'],
            'domingo'           => ['2026-12-13', '08:00', 'motivo válido', 'domingos'],
            'hora mala'         => ['2026-12-07', '8 y cuarto', 'motivo válido', 'hora'],
            'hora vacía'        => ['2026-12-07', '', 'motivo válido', 'hora'],
            'a futuro'          => ['2026-12-14', '10:01', 'motivo válido', 'futuro'],
            'día futuro'        => ['2026-12-15', '08:00', 'motivo válido', 'futuro'],
            'sin motivo'        => ['2026-12-07', '08:00', '', 'motivo'],
            'motivo muy corto'  => ['2026-12-07', '08:00', 'olvi', 'motivo'],
            'motivo en blanco'  => ['2026-12-07', '08:00', '      ', 'motivo'],
        ];
    }

    /** @dataProvider marcasManualesInvalidas */
    public function test_una_marca_manual_invalida_se_rechaza(mixed $fecha, mixed $hora, mixed $motivo, string $palabra): void
    {
        $e = [];
        $this->assertNull(asis_validar_marca_manual($fecha, $hora, $motivo, '2026-12-14 10:00:00', $e));
        $this->assertNotEmpty($e);
        $this->assertStringContainsStringIgnoringCase($palabra, implode(' ', $e));
    }

    public function test_una_marca_manual_a_la_hora_exacta_de_ahora_es_valida(): void
    {
        $e = [];
        $this->assertNotNull(asis_validar_marca_manual('2026-12-14', '10:00', 'Motivo válido', '2026-12-14 10:00:30', $e));
    }

    public function test_la_sal_del_pin_sale_del_env_y_exige_una_cadena_larga(): void
    {
        $anterior = $_ENV['ASIS_PIN_SALT'] ?? null;
        try {
            unset($_ENV['ASIS_PIN_SALT']);
            $this->assertSalIncorrecta();

            $_ENV['ASIS_PIN_SALT'] = 'corta';
            $this->assertSalIncorrecta();

            $_ENV['ASIS_PIN_SALT'] = 'una-sal-bastante-larga-123';
            $this->assertSame('una-sal-bastante-larga-123', asis_pin_salt());
        } finally {
            if ($anterior === null) {
                unset($_ENV['ASIS_PIN_SALT']);
            } else {
                $_ENV['ASIS_PIN_SALT'] = $anterior;
            }
        }
    }

    private function assertSalIncorrecta(): void
    {
        try {
            asis_pin_salt();
            $this->fail('Sin una sal válida no se puede calcular ningún PIN.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ASIS_PIN_SALT', $e->getMessage());
        }
    }

    public function test_el_uuid_tiene_formato_de_version_4_y_no_se_repite(): void
    {
        $a = asis_uuid_v4();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a);
        $this->assertNotSame($a, asis_uuid_v4());
    }

    public function test_todos_los_avisos_tienen_texto(): void
    {
        foreach (['falta_salida', 'jornada_larga', 'domingo', 'jornada_corta', 'marca_de_mas', 'tardanza'] as $codigo) {
            $this->assertNotSame($codigo, asis_texto_aviso($codigo), "falta el texto de $codigo");
        }
        $this->assertSame('otro', asis_texto_aviso('otro'));
        foreach (ASIS_AVISOS_A_REVISAR as $codigo) {
            $this->assertNotSame($codigo, asis_texto_aviso($codigo));
        }
    }

    public function test_el_horario_en_texto_tiene_dos_digitos(): void
    {
        $this->assertSame('08:05', asis_hhmm(485));
        $this->assertSame('00:00', asis_hhmm(0));
        $this->assertSame('23:59', asis_hhmm(1439));
    }
}
