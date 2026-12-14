<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Lo que la tablet manda al servidor: formato del token y revisión de cada marca (funciones puras). */
final class AsistenciaKioscoTest extends TestCase
{
    private const UUID = '3f2b8c1e-5a4d-4e7b-9c10-0d6a7b8e9f11';
    private const HASH = 'e51016e700a0f187d02923eb67198bcee90093e8ed519b1848a348bb0a57b642';

    private float $ahora;

    protected function setUp(): void
    {
        $this->ahora = (float)strtotime('2026-12-14 09:00:00') + 0.5;   // un lunes
    }

    private function marca(array $cambios = []): array
    {
        return array_merge([
            'uuid'        => self::UUID,
            'empleado_id' => 7,
            'momento_ms'  => strtotime('2026-12-14 08:58:30') * 1000,
            'pin_hash'    => self::HASH,
        ], $cambios);
    }

    // ── token ────────────────────────────────────────────────────────────────

    public function test_el_token_son_48_hexadecimales_en_minuscula(): void
    {
        $this->assertTrue(asis_token_valido(str_repeat('a1', 24)));
        $this->assertTrue(asis_token_valido(bin2hex(random_bytes(24))));
    }

    /** @return array<string, array{mixed}> */
    public static function tokensInvalidos(): array
    {
        return [
            'vacío'          => [''],
            'null'           => [null],
            'número'         => [123],
            'arreglo'        => [['a']],
            '47 caracteres'  => [str_repeat('a', 47)],
            '49 caracteres'  => [str_repeat('a', 49)],
            'mayúsculas'     => [str_repeat('A1', 24)],
            'no hexadecimal' => [str_repeat('g', 48)],
            'con salto'      => [str_repeat('a', 47) . "\n"],
            'con espacio'    => [' ' . str_repeat('a', 47)],
        ];
    }

    /** @dataProvider tokensInvalidos */
    public function test_un_token_mal_formado_se_rechaza(mixed $token): void
    {
        $this->assertFalse(asis_token_valido($token));
    }

    // ── asis_entero ──────────────────────────────────────────────────────────

    public function test_los_numeros_de_json_se_pasan_a_entero(): void
    {
        $this->assertSame(1765700000000, asis_entero(1765700000000));
        $this->assertSame(1765700000000, asis_entero(1765700000000.6));    // el JS puede mandar milisegundos con decimales
        $this->assertSame(12, asis_entero('12'));
        $this->assertSame(0, asis_entero('abc'));
        $this->assertSame(0, asis_entero(null));
        $this->assertSame(0, asis_entero(true));
        $this->assertSame(0, asis_entero([1]));
        $this->assertSame(0, asis_entero(NAN));
        $this->assertSame(0, asis_entero(INF));
        $this->assertSame(0, asis_entero(1.0e30));
    }

    // ── revisión de una marca ────────────────────────────────────────────────

    public function test_una_marca_correcta_queda_en_limpio(): void
    {
        $r = asis_validar_entrada_tablet($this->marca(), $this->ahora);
        $this->assertTrue($r['ok']);
        $this->assertSame(self::UUID, $r['uuid']);
        $this->assertSame(7, $r['empleado_id']);
        $this->assertSame(self::HASH, $r['pin_hash']);
        $this->assertSame(strtotime('2026-12-14 08:58:30'), $r['momento']);
        $this->assertSame(90, $r['demora_seg'], 'llegó 90 segundos después del toque');
    }

    public function test_el_uuid_y_el_hash_se_pasan_a_minuscula_y_los_campos_de_mas_se_ignoran(): void
    {
        $r = asis_validar_entrada_tablet(
            $this->marca(['uuid' => strtoupper(self::UUID), 'pin_hash' => strtoupper(self::HASH), 'foto' => 'data:image/jpeg;base64,AAAA', 'x' => 1]),
            $this->ahora
        );
        $this->assertTrue($r['ok']);
        $this->assertSame(self::UUID, $r['uuid']);
        $this->assertSame(self::HASH, $r['pin_hash']);
        $this->assertArrayNotHasKey('foto', $r);
    }

    public function test_acepta_el_empleado_y_los_milisegundos_como_decimal_o_texto(): void
    {
        $r = asis_validar_entrada_tablet(
            $this->marca(['empleado_id' => '7', 'momento_ms' => strtotime('2026-12-14 08:58:30') * 1000 + 0.5]),
            $this->ahora
        );
        $this->assertTrue($r['ok']);
        $this->assertSame(7, $r['empleado_id']);
        $this->assertSame(strtotime('2026-12-14 08:58:30'), $r['momento']);
    }

    /** @return array<string, array{mixed}> */
    public static function cuerposQueNoSonUnaMarca(): array
    {
        return ['null' => [null], 'texto' => ['hola'], 'número' => [5], 'verdadero' => [true]];
    }

    /** @dataProvider cuerposQueNoSonUnaMarca */
    public function test_si_no_es_un_objeto_json_responde_400(mixed $cuerpo): void
    {
        $r = asis_validar_entrada_tablet($cuerpo, $this->ahora);
        $this->assertFalse($r['ok']);
        $this->assertSame(400, $r['estado']);
        $this->assertSame('json_invalido', $r['error']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function datosInvalidos(): array
    {
        return [
            'sin uuid'            => [['uuid' => null]],
            'uuid mal formado'    => [['uuid' => '1234']],
            'uuid con ñ'          => [['uuid' => '3f2b8c1e-5a4d-4e7b-9c10-0d6a7b8e9f1ñ']],
            'uuid numérico'       => [['uuid' => 12345]],
            'sin empleado'        => [['empleado_id' => null]],
            'empleado cero'       => [['empleado_id' => 0]],
            'empleado negativo'   => [['empleado_id' => -3]],
            'empleado texto'      => [['empleado_id' => 'juan']],
            'sin momento'         => [['momento_ms' => null]],
            'momento cero'        => [['momento_ms' => 0]],
            'momento negativo'    => [['momento_ms' => -5]],
            'sin hash'            => [['pin_hash' => null]],
            'hash de 63'          => [['pin_hash' => str_repeat('a', 63)]],
            'hash de 65'          => [['pin_hash' => str_repeat('a', 65)]],
            'hash no hexadecimal' => [['pin_hash' => str_repeat('z', 64)]],
            'hash numérico'       => [['pin_hash' => 12345]],
        ];
    }

    /**
     * @dataProvider datosInvalidos
     * @param array<string, mixed> $cambios
     */
    public function test_los_datos_incompletos_o_mal_formados_responden_422(array $cambios): void
    {
        $r = asis_validar_entrada_tablet($this->marca($cambios), $this->ahora);
        $this->assertFalse($r['ok']);
        $this->assertSame(422, $r['estado']);
        $this->assertSame('datos_invalidos', $r['error']);
    }

    public function test_una_marca_a_futuro_se_toma_como_de_ahora(): void
    {
        $adelantada = $this->marca(['momento_ms' => strtotime('2026-12-14 09:30:00') * 1000]);
        $r = asis_validar_entrada_tablet($adelantada, $this->ahora);
        $this->assertTrue($r['ok']);
        $this->assertSame(strtotime('2026-12-14 09:00:00'), $r['momento']);
        $this->assertSame(0, $r['demora_seg']);

        $unSegundo = $this->marca(['momento_ms' => strtotime('2026-12-14 09:00:01') * 1000]);   // por poco que se adelante
        $this->assertSame(strtotime('2026-12-14 09:00:00'), asis_validar_entrada_tablet($unSegundo, $this->ahora)['momento']);

        $justa = $this->marca(['momento_ms' => strtotime('2026-12-14 09:00:00') * 1000]);       // la hora exacta no se toca
        $this->assertSame(strtotime('2026-12-14 09:00:00'), asis_validar_entrada_tablet($justa, $this->ahora)['momento']);
    }

    public function test_hasta_31_dias_se_acepta_y_mas_viejo_no(): void
    {
        $ahora = (float)strtotime('2026-12-14 09:00:00');
        $treintaYUno = $this->marca(['momento_ms' => strtotime('2026-11-13 09:00:00') * 1000]);   // sábado, 31 días
        $this->assertTrue(asis_validar_entrada_tablet($treintaYUno, $ahora)['ok']);

        $treintaYDos = $this->marca(['momento_ms' => strtotime('2026-11-12 08:59:59') * 1000]);   // jueves, 31 días y 1 segundo
        $r = asis_validar_entrada_tablet($treintaYDos, $ahora);
        $this->assertSame([422, 'marca_muy_vieja'], [$r['estado'], $r['error']]);
    }

    public function test_el_domingo_no_se_ficha_pero_el_sabado_si(): void
    {
        $domingo = asis_validar_entrada_tablet($this->marca(['momento_ms' => strtotime('2026-12-13 10:00:00') * 1000]), $this->ahora);
        $this->assertFalse($domingo['ok']);
        $this->assertSame([422, 'domingo'], [$domingo['estado'], $domingo['error']]);

        $sabado = asis_validar_entrada_tablet($this->marca(['momento_ms' => strtotime('2026-12-12 10:00:00') * 1000]), $this->ahora);
        $this->assertTrue($sabado['ok']);

        $finDelSabado = asis_validar_entrada_tablet($this->marca(['momento_ms' => strtotime('2026-12-12 23:59:59') * 1000]), $this->ahora);
        $this->assertTrue($finDelSabado['ok']);
        $inicioDelDomingo = asis_validar_entrada_tablet($this->marca(['momento_ms' => strtotime('2026-12-13 00:00:00') * 1000]), $this->ahora);
        $this->assertSame('domingo', $inicioDelDomingo['error']);
    }

    public function test_una_marca_adelantada_del_sabado_a_la_noche_se_toma_como_de_ahora_y_sigue_siendo_sabado(): void
    {
        $sabadoNoche = (float)strtotime('2026-12-12 23:59:30');
        $r = asis_validar_entrada_tablet($this->marca(['momento_ms' => strtotime('2026-12-13 00:00:10') * 1000]), $sabadoNoche);
        $this->assertTrue($r['ok'], 'una marca adelantada se toma como "ahora", que todavía es sábado');
        $this->assertSame(strtotime('2026-12-12 23:59:30'), $r['momento']);
    }

    public function test_los_dias_de_fichaje_son_de_lunes_a_sabado(): void
    {
        $this->assertSame([1, 2, 3, 4, 5, 6], ASIS_DIAS_FICHAJE);
    }
}
