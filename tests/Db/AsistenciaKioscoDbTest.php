<?php

declare(strict_types=1);

namespace Tests\Db;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * La tablet de fichaje sobre la base real (esquema 008), dentro de una transacción que se revierte.
 * Las fechas son de 2099 y los empleados se crean en la prueba: nunca se mezclan con datos reales.
 */
final class AsistenciaKioscoDbTest extends TestCase
{
    use ConexionDb;

    private const SAL = 'sal-de-prueba-0123456789';
    private const PIN = '48215';

    /** @var string|null */
    private static $salAnterior;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(ESQUEMA_ASISTENCIA);
        self::$salAnterior = $_ENV['ASIS_PIN_SALT'] ?? null;
        $_ENV['ASIS_PIN_SALT'] = self::SAL;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$salAnterior === null) {
            unset($_ENV['ASIS_PIN_SALT']);
        } else {
            $_ENV['ASIS_PIN_SALT'] = self::$salAnterior;
        }
    }

    // ── ayudas ───────────────────────────────────────────────────────────────

    private function dia(int $n): string    // 0 = lunes … 5 = sábado, 6 = domingo de la semana de prueba
    {
        return sumar_dias($this->lunesDePrueba(), $n);
    }

    private function ts(int $dia, string $hora): int
    {
        return (int)strtotime($this->dia($dia) . ' ' . $hora);
    }

    /** @return array{id: int, nombre: string} */
    private function tablet(): array
    {
        $t = asis_dispositivo_crear(self::$pdo, 'Tablet de prueba', self::$usuarioId);
        $d = asis_dispositivo_autenticar(self::$pdo, $t['token']);
        $this->assertNotNull($d);
        return $d;
    }

    /** @return array{id: int, nombre: string} */
    private function empleadoConPin(string $pin = self::PIN): array
    {
        return $this->crearEmpleado(asis_pin_hash($pin, self::SAL));
    }

    private function cuerpo(array $emp, int $momento, array $cambios = []): array
    {
        return array_merge([
            'uuid'        => asis_uuid_v4(),
            'empleado_id' => $emp['id'],
            'momento_ms'  => $momento * 1000,
            'pin_hash'    => asis_pin_hash(self::PIN, self::SAL),
        ], $cambios);
    }

    private function cantidadDeMarcas(int $empleadoId): int
    {
        $st = self::$pdo->prepare('SELECT COUNT(*) FROM asis_marcas WHERE empleado_id = ?');
        $st->execute([$empleadoId]);
        return (int)$st->fetchColumn();
    }

    // ── tablets ──────────────────────────────────────────────────────────────

    public function test_crear_una_tablet_guarda_solo_el_hash_del_token_y_lo_audita(): void
    {
        $this->iniciarSesion('admin');
        $t = asis_dispositivo_crear(self::$pdo, '  Tablet   del  taller ', self::$usuarioId);

        $this->assertTrue(asis_token_valido($t['token']));
        $this->assertSame('Tablet del taller', $t['nombre']);

        $fila = self::$pdo->query('SELECT * FROM asis_dispositivos WHERE id = ' . $t['id'])->fetch();
        $this->assertSame(hash('sha256', $t['token']), $fila['token_hash']);
        $this->assertStringNotContainsString($t['token'], implode('|', array_map('strval', $fila)));
        $this->assertSame(1, (int)$fila['activo']);
        $this->assertSame(self::$usuarioId, (int)$fila['creado_por']);
        $this->assertNull($fila['ultimo_contacto']);

        $audit = self::$pdo->query("SELECT accion, despues FROM auditoria WHERE entidad = 'dispositivo' AND entidad_id = " . $t['id'])->fetch();
        $this->assertSame('crear_tablet', $audit['accion']);
        $this->assertStringNotContainsString($t['token'], (string)$audit['despues']);
    }

    public function test_el_nombre_de_la_tablet_es_obligatorio(): void
    {
        foreach (['', ' ', 'a', str_repeat('x', 101)] as $nombre) {
            try {
                asis_dispositivo_crear(self::$pdo, $nombre, self::$usuarioId);
                $this->fail('Tendría que rechazar el nombre "' . $nombre . '".');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('nombre', $e->getMessage());
            }
        }
        $this->assertSame(0, (int)self::$pdo->query("SELECT COUNT(*) FROM asis_dispositivos WHERE nombre = 'a'")->fetchColumn());
    }

    public function test_el_token_identifica_la_tablet_y_anota_el_contacto(): void
    {
        $t = asis_dispositivo_crear(self::$pdo, 'Tablet de la entrada', self::$usuarioId);

        $d = asis_dispositivo_autenticar(self::$pdo, $t['token']);
        $this->assertSame(['id' => $t['id'], 'nombre' => 'Tablet de la entrada'], $d);
        $contacto = self::$pdo->query('SELECT ultimo_contacto FROM asis_dispositivos WHERE id = ' . $t['id'])->fetchColumn();
        $this->assertNotNull($contacto);
    }

    public function test_un_token_ajeno_mal_formado_o_de_una_tablet_dada_de_baja_no_sirve(): void
    {
        $this->iniciarSesion('admin');
        $t = asis_dispositivo_crear(self::$pdo, 'Tablet vieja', self::$usuarioId);

        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, bin2hex(random_bytes(24))), 'formato válido pero no existe');
        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, strtoupper($t['token'])), 'mayúsculas');
        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, hash('sha256', $t['token'])), 'el hash no es el token');
        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, ''));
        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, null));

        asis_dispositivo_baja(self::$pdo, $t['id'], self::$usuarioId);
        $this->assertNull(asis_dispositivo_autenticar(self::$pdo, $t['token']), 'dada de baja');
    }

    public function test_dar_de_baja_una_tablet_conserva_sus_marcas_y_queda_auditado(): void
    {
        $this->iniciarSesion('admin');
        $t = asis_dispositivo_crear(self::$pdo, 'Tablet de prueba', self::$usuarioId);
        $d = asis_dispositivo_autenticar(self::$pdo, $t['token']);
        $emp = $this->empleadoConPin();
        $ahora = (float)$this->ts(0, '08:00:30');
        asis_recibir_marca(self::$pdo, $d, $this->cuerpo($emp, $this->ts(0, '08:00:00')), $ahora);

        asis_dispositivo_baja(self::$pdo, $t['id'], self::$usuarioId);

        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));
        $audit = self::$pdo->query("SELECT antes, despues FROM auditoria WHERE accion = 'baja_tablet' AND entidad_id = " . $t['id'])->fetch();
        $this->assertStringContainsString('"activo":1', (string)$audit['antes']);
        $this->assertStringContainsString('"activo":0', (string)$audit['despues']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/ya estaba dada de baja/');
        asis_dispositivo_baja(self::$pdo, $t['id'], self::$usuarioId);
    }

    public function test_dar_de_baja_una_tablet_que_no_existe_falla(): void
    {
        $this->expectException(RuntimeException::class);
        asis_dispositivo_baja(self::$pdo, 999999999, self::$usuarioId);
    }

    // ── estado que baja la tablet ────────────────────────────────────────────

    public function test_el_estado_trae_solo_empleados_activos_con_pin_y_el_horario(): void
    {
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $conPin = $this->empleadoConPin();
        $otro   = $this->empleadoConPin('73914');
        $sinPin = $this->crearEmpleado();
        $inactivo = $this->empleadoConPin('26057');
        self::$pdo->exec('UPDATE empleados SET activo = 0 WHERE id = ' . $inactivo['id']);
        self::$pdo->exec("DELETE FROM asis_config");
        self::$pdo->exec("INSERT INTO asis_config (clave, valor) VALUES ('hora_entrada', '07:30'), ('hora_salida', '16:30'), ('tolerancia_min', '10')");

        $ahora = $this->ts(1, '09:15:00') + 0.25;
        $e = asis_estado_tablet(self::$pdo, $disp, $ahora);

        $this->assertTrue($e['ok']);
        $this->assertSame($this->dia(1), $e['fecha']);
        $this->assertSame((int)round($ahora * 1000), $e['ahora_ms']);
        $this->assertSame('Tablet de prueba', $e['dispositivo']);
        $this->assertSame(self::SAL, $e['pin_salt']);
        $this->assertSame(
            ['hora_entrada' => '07:30', 'tolerancia_min' => 10, 'dias_laborales' => [1, 2, 3, 4, 5, 6], 'separacion_min' => 2, 'pin_largo' => 5],
            $e['config']
        );

        $propios = array_values(array_filter($e['empleados'], static fn(array $x): bool => strpos($x['nombre'], '__phpunit_') === 0));
        $ids = array_column($propios, 'id');
        $this->assertContains($conPin['id'], $ids);
        $this->assertContains($otro['id'], $ids);
        $this->assertNotContains($sinPin['id'], $ids, 'sin PIN no ficha: se carga a mano');
        $this->assertNotContains($inactivo['id'], $ids);
        foreach ($e['empleados'] as $x) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $x['pin_hash']);
            $this->assertIsInt($x['id']);
        }
        $este = array_values(array_filter($propios, static fn(array $x): bool => $x['id'] === $conPin['id']))[0];
        $this->assertSame(asis_pin_hash(self::PIN, self::SAL), $este['pin_hash']);
    }

    public function test_el_estado_trae_las_marcas_de_hoy_en_milisegundos_sin_las_anuladas_ni_las_de_otros_dias(): void
    {
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $a = $this->empleadoConPin();
        $b = $this->empleadoConPin('73914');
        $sinPin = $this->crearEmpleado();
        $ahora = (float)$this->ts(2, '10:00:00');
        $recibir = fn(array $emp, int $dia, string $hora) => asis_agregar_marca_manual(self::$pdo, $emp['id'], $this->dia($dia), $hora, 'Carga de prueba', self::$usuarioId, '2100-01-01 00:00:00');

        $recibir($a, 2, '08:00');
        $recibir($a, 2, '17:00');
        $recibir($b, 1, '08:00');                           // ayer
        $recibir($b, 3, '08:00');                           // mañana
        $anulada = $recibir($b, 2, '08:30');
        asis_anular_marca(self::$pdo, $anulada, 'Toque equivocado', self::$usuarioId);
        $recibir($sinPin, 2, '08:00');

        $e = asis_estado_tablet(self::$pdo, $disp, $ahora);
        $hoy = (array)$e['marcas_hoy'];

        $this->assertSame([$this->ts(2, '08:00:00') * 1000, $this->ts(2, '17:00:00') * 1000], $hoy[$a['id']]);
        $this->assertArrayNotHasKey($b['id'], $hoy);
        $this->assertArrayNotHasKey($sinPin['id'], $hoy);
    }

    public function test_sin_la_sal_del_pin_el_estado_no_se_entrega(): void
    {
        $disp = $this->tablet();
        $_ENV['ASIS_PIN_SALT'] = '';
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/ASIS_PIN_SALT/');
            asis_estado_tablet(self::$pdo, $disp, (float)$this->ts(0, '09:00:00'));
        } finally {
            $_ENV['ASIS_PIN_SALT'] = self::SAL;
        }
    }

    // ── marcas que sube la tablet ────────────────────────────────────────────

    public function test_una_marca_correcta_se_guarda_con_su_tablet_y_su_demora(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $cuerpo = $this->cuerpo($emp, $this->ts(0, '08:03:10'));

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $cuerpo, (float)$this->ts(0, '08:03:40') + 0.7);

        $this->assertSame(200, $estado);
        $this->assertTrue($r['ok']);
        $this->assertArrayNotHasKey('repetida', $r);
        $this->assertSame($this->dia(0) . ' 08:03:10', $r['momento']);
        $this->assertSame(30, $r['demora_seg']);

        $fila = self::$pdo->query('SELECT * FROM asis_marcas WHERE id = ' . $r['id'])->fetch();
        $this->assertSame($cuerpo['uuid'], $fila['uuid']);
        $this->assertSame($emp['id'], (int)$fila['empleado_id']);
        $this->assertSame('kiosco', $fila['origen']);
        $this->assertSame($disp['id'], (int)$fila['dispositivo_id']);
        $this->assertSame($this->dia(0) . ' 08:03:10', $fila['momento']);
        $this->assertSame($this->dia(0) . ' 08:03:40', $fila['recibido_en']);
        $this->assertSame(30, (int)$fila['demora_seg']);
        $this->assertNull($fila['usuario_id']);
        $this->assertNull($fila['motivo']);
        $this->assertSame(0, (int)$fila['anulada']);
    }

    public function test_una_marca_que_llega_tarde_por_falta_de_internet_se_guarda_con_su_demora(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '08:00:00')), (float)$this->ts(0, '13:00:00'));

        $this->assertSame(200, $estado);
        $this->assertSame(5 * 3600, $r['demora_seg']);
        $this->assertSame($this->dia(0) . ' 08:00:00', $r['momento'], 'se guarda la hora del toque, no la de llegada');
    }

    public function test_reenviar_la_misma_marca_no_la_duplica(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $cuerpo = $this->cuerpo($emp, $this->ts(0, '08:00:00'));
        $ahora = (float)$this->ts(0, '08:00:05');

        [, $primera] = asis_recibir_marca(self::$pdo, $disp, $cuerpo, $ahora);
        [$estado, $segunda] = asis_recibir_marca(self::$pdo, $disp, $cuerpo, $ahora + 90);

        $this->assertArrayNotHasKey('repetida', $primera);
        $this->assertSame(200, $estado);
        $this->assertSame(['ok' => true, 'repetida' => true], $segunda);
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_un_doble_toque_a_menos_de_dos_minutos_se_ignora_y_a_dos_minutos_justos_no(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $ahora = (float)$this->ts(0, '09:00:00');
        $mandar = fn(string $hora) => asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, $hora)), $ahora)[1];

        $this->assertArrayNotHasKey('repetida', $mandar('08:00:00'));
        $this->assertTrue($mandar('08:01:59')['repetida'], '119 segundos después: es el mismo toque');
        $this->assertTrue($mandar('07:58:01')['repetida'], '119 segundos antes: también');
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));

        $this->assertArrayNotHasKey('repetida', $mandar('08:02:00'), '120 segundos: ya es otra marca');
        $this->assertSame(2, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_una_marca_anulada_no_cuenta_como_doble_toque(): void
    {
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $ahora = (float)$this->ts(0, '09:00:00');

        [, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '08:00:00')), $ahora);
        asis_anular_marca(self::$pdo, $r['id'], 'Toque equivocado', self::$usuarioId);

        [, $otra] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '08:00:30')), $ahora);
        $this->assertArrayNotHasKey('repetida', $otra);
        $this->assertSame(2, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_el_doble_toque_de_un_empleado_no_afecta_a_otro(): void
    {
        $disp = $this->tablet();
        $a = $this->empleadoConPin();
        $b = $this->empleadoConPin('73914');
        $ahora = (float)$this->ts(0, '09:00:00');

        asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($a, $this->ts(0, '08:00:00')), $ahora);
        [, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($b, $this->ts(0, '08:00:10'), ['pin_hash' => asis_pin_hash('73914', self::SAL)]), $ahora);

        $this->assertArrayNotHasKey('repetida', $r);
        $this->assertSame(1, $this->cantidadDeMarcas($b['id']));
    }

    public function test_el_pin_se_verifica_en_el_servidor(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $sinPin = $this->crearEmpleado();
        $inactivo = $this->empleadoConPin('73914');
        self::$pdo->exec('UPDATE empleados SET activo = 0 WHERE id = ' . $inactivo['id']);
        $ahora = (float)$this->ts(0, '09:00:00');
        $hora = $this->ts(0, '08:00:00');
        $mandar = fn(array $cuerpo) => asis_recibir_marca(self::$pdo, $disp, $cuerpo, $ahora);

        $this->assertSame([422, ['ok' => false, 'error' => 'pin_incorrecto']],
            $mandar($this->cuerpo($emp, $hora, ['pin_hash' => asis_pin_hash('11112', self::SAL)])), 'otro PIN');
        $this->assertSame([422, ['ok' => false, 'error' => 'pin_incorrecto']],
            $mandar($this->cuerpo($emp, $hora, ['pin_hash' => str_repeat('0', 64)])), 'hash cualquiera');
        $this->assertSame([422, ['ok' => false, 'error' => 'pin_incorrecto']],
            $mandar($this->cuerpo($sinPin, $hora)), 'empleado sin PIN');
        $this->assertSame([422, ['ok' => false, 'error' => 'empleado_inactivo']],
            $mandar($this->cuerpo($inactivo, $hora, ['pin_hash' => asis_pin_hash('73914', self::SAL)])));
        $this->assertSame([422, ['ok' => false, 'error' => 'empleado_inexistente']],
            $mandar($this->cuerpo(['id' => 999999999], $hora)));

        foreach ([$emp, $sinPin, $inactivo] as $e) {
            $this->assertSame(0, $this->cantidadDeMarcas($e['id']), 'un rechazo no deja marcas');
        }
    }

    public function test_si_se_cambio_el_pin_la_marca_con_el_pin_viejo_se_rechaza(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        $cuerpo = $this->cuerpo($emp, $this->ts(0, '08:00:00'));
        self::$pdo->prepare('UPDATE empleados SET pin_hash = ? WHERE id = ?')->execute([asis_pin_hash('73914', self::SAL), $emp['id']]);

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $cuerpo, (float)$this->ts(0, '08:01:00'));

        $this->assertSame(422, $estado);
        $this->assertSame('pin_incorrecto', $r['error']);
    }

    public function test_no_se_acepta_el_domingo_ni_una_marca_vieja_ni_una_a_futuro_pasa_como_futura(): void
    {
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(6, '10:00:00')), (float)$this->ts(6, '10:00:30'));
        $this->assertSame([422, 'domingo'], [$estado, $r['error']]);

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '08:00:00')), (float)$this->ts(0, '08:00:00') + 40 * 86400);
        $this->assertSame([422, 'marca_muy_vieja'], [$estado, $r['error']]);
        $this->assertSame(0, $this->cantidadDeMarcas($emp['id']));

        $ahora = (float)$this->ts(0, '09:00:00');
        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '11:00:00')), $ahora);
        $this->assertSame(200, $estado);
        $this->assertSame($this->dia(0) . ' 09:00:00', $r['momento'], 'una marca del futuro se toma como de ahora');
    }

    public function test_un_cuerpo_que_no_es_json_de_marca_responde_400_o_422(): void
    {
        $disp = $this->tablet();
        $ahora = (float)$this->ts(0, '09:00:00');

        $this->assertSame([400, ['ok' => false, 'error' => 'json_invalido']], asis_recibir_marca(self::$pdo, $disp, null, $ahora));
        $this->assertSame([422, ['ok' => false, 'error' => 'datos_invalidos']], asis_recibir_marca(self::$pdo, $disp, [], $ahora));
    }

    public function test_las_marcas_llegadas_despues_de_liquidar_se_guardan_igual(): void
    {
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, creado_por, origen, liquidado_en)
             VALUES ('jornal', ?, ?, ?, 3500, 0, 0, ?, 'fichaje', NOW())"
        )->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba(), self::$usuarioId]);
        $this->assertNotNull(asis_liquidacion_por_fichaje(self::$pdo, $emp['id'], $this->lunesDePrueba()));

        [$estado, $r] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(2, '17:00:00')), (float)$this->ts(3, '09:00:00'));

        $this->assertSame(200, $estado);
        $this->assertArrayNotHasKey('repetida', $r);
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']), 'la tablet no pierde un toque; Fichajes lo señala');
    }

    public function test_las_marcas_llegadas_con_la_semana_cerrada_se_guardan_igual(): void
    {
        if (!migracion_aplicada(self::$pdo, ESQUEMA_SEMANAS_CERRADAS)) {
            $this->markTestSkipped('Requiere el esquema 006 (semanas cerradas).');
        }
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        self::$pdo->prepare("INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)")
            ->execute([$this->lunesDePrueba(), self::$usuarioId]);
        $this->assertTrue(semana_esta_cerrada(self::$pdo, $this->lunesDePrueba()));

        [$estado] = asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(2, '17:00:00')), (float)$this->ts(4, '09:00:00'));

        $this->assertSame(200, $estado);
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_las_marcas_de_la_tablet_suman_en_la_semana_como_cualquier_otra(): void
    {
        $this->iniciarSesion('admin');
        $disp = $this->tablet();
        $emp = $this->empleadoConPin();
        self::$pdo->exec('DELETE FROM asis_config');
        self::$pdo->exec("INSERT INTO asis_config (clave, valor) VALUES ('hora_entrada', '08:00'), ('hora_salida', '17:00'), ('tolerancia_min', '5')");

        asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '08:03:20')), (float)$this->ts(0, '08:03:30'));
        asis_recibir_marca(self::$pdo, $disp, $this->cuerpo($emp, $this->ts(0, '17:05:00')), (float)$this->ts(0, '17:05:10'));

        $semana = asis_semana_empleado(self::$pdo, $emp['id'], $this->lunesDePrueba(), '2100-01-01');
        $this->assertSame(545, $semana['minutos'], '08:03 entra por la tolerancia: de 08:00 a 17:05');
        $this->assertSame(1, $semana['dias_trabajados']);
    }
}
