<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Lo que leen y guardan las pantallas de Asistencia sobre la base real (esquema 008), dentro de una transacción que
 * se revierte. Las semanas son de 2099 y los empleados se crean en la prueba: nunca se mezclan con datos reales.
 */
final class AsistenciaPantallasDbTest extends TestCase
{
    use ConexionDb;

    private const SAL   = 'sal-de-prueba-0123456789';
    private const AHORA = '2100-01-01 00:00:00';   // para que las fechas de 2099 no cuenten como "a futuro"
    private const HOY   = '2100-01-01';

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

    private function dia(int $n): string   // 0 = lunes … 5 = sábado de la semana de prueba
    {
        return sumar_dias($this->lunesDePrueba(), $n);
    }

    private function conPin(string $pin = '48215'): array
    {
        return $this->crearEmpleado(asis_pin_hash($pin, self::SAL));
    }

    private function inactivar(array $emp): void
    {
        self::$pdo->prepare('UPDATE empleados SET activo = 0 WHERE id = ?')->execute([$emp['id']]);
    }

    private function marcar(array $emp, int $dia, string $hora): int
    {
        return asis_agregar_marca_manual(self::$pdo, $emp['id'], $this->dia($dia), $hora, 'Carga de prueba', self::$usuarioId, self::AHORA);
    }

    private function liquidar(array $emp, string $origen, string $liquidadoEn): int
    {
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, creado_por, origen, liquidado_en)
             VALUES ('jornal', ?, ?, ?, 3500, 0, 0, ?, ?, ?)"
        )->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba(), self::$usuarioId, $origen, $liquidadoEn]);
        return (int)self::$pdo->lastInsertId();
    }

    /** La fila de ese empleado en la pantalla Fichajes, o null si no aparece. */
    private function filaSemana(array $emp): ?array
    {
        foreach (asis_resumen_semana(self::$pdo, $this->lunesDePrueba(), self::HOY) as $fila) {
            if ($fila['id'] === $emp['id']) {
                return $fila;
            }
        }
        return null;
    }

    private function auditorias(string $accion): int
    {
        $st = self::$pdo->prepare('SELECT COUNT(*) FROM auditoria WHERE accion = ?');
        $st->execute([$accion]);
        return (int)$st->fetchColumn();
    }

    // ── Fichajes ─────────────────────────────────────────────────────────────

    public function test_la_semana_lista_a_los_que_fichan_y_a_los_que_tienen_marcas(): void
    {
        $this->iniciarSesion('admin');
        $conPin = $this->conPin();
        $sinPin = $this->crearEmpleado();
        $sinPinConMarcas = $this->crearEmpleado();
        $baja = $this->conPin('73019');
        $bajaConMarcas = $this->crearEmpleado();
        $this->marcar($sinPinConMarcas, 0, '08:00');
        $this->marcar($bajaConMarcas, 0, '08:00');
        $this->inactivar($baja);
        $this->inactivar($bajaConMarcas);

        $this->assertSame('sin_marcas', $this->filaSemana($conPin)['situacion']['codigo']);
        $this->assertNull($this->filaSemana($sinPin), 'sin PIN y sin marcas no tiene nada que mostrar');
        $this->assertNotNull($this->filaSemana($sinPinConMarcas));
        $this->assertNull($this->filaSemana($baja), 'inactivo y sin marcas no aparece');
        $this->assertNotNull($this->filaSemana($bajaConMarcas), 'con marcas aparece aunque ya no esté activo');
    }

    public function test_las_marcas_anuladas_se_ven_pero_no_cuentan(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->conPin();
        $this->marcar($emp, 0, '08:00');
        $this->marcar($emp, 0, '17:00');
        $toqueDeMas = $this->marcar($emp, 0, '19:00');
        asis_anular_marca(self::$pdo, $toqueDeMas, 'Toque por error', self::$usuarioId);

        $fila = $this->filaSemana($emp);

        $this->assertSame(540, $fila['semana']['minutos']);
        $this->assertCount(3, $fila['marcas'][$this->dia(0)]);
        $anuladas = array_values(array_filter($fila['marcas'][$this->dia(0)], static fn(array $m): bool => $m['anulada']));
        $this->assertSame(['19:00', 'Toque por error'], [$anuladas[0]['hora'], $anuladas[0]['motivo_anulacion']]);
        $this->assertSame('lista', $fila['situacion']['codigo']);
        $this->assertTrue($fila['editable']);
    }

    public function test_liquidar_por_fichaje_cierra_las_marcas_y_senala_las_que_llegaron_despues(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->conPin();
        $antes = $this->marcar($emp, 0, '08:00');
        $despues = $this->marcar($emp, 0, '17:00');
        self::$pdo->prepare("UPDATE asis_marcas SET recibido_en = '2019-01-01 08:00:00' WHERE id = ?")->execute([$antes]);
        $cierreId = $this->liquidar($emp, 'fichaje', '2020-01-01 00:00:00');

        $fila = $this->filaSemana($emp);

        $this->assertSame('liquidada', $fila['situacion']['codigo']);
        $this->assertFalse($fila['editable']);
        $this->assertSame($cierreId, $fila['liquidacion_id']);
        $this->assertNull($fila['manual_id']);
        $this->assertSame([$despues], $fila['llegaron_tarde']);
    }

    public function test_la_semana_senala_las_marcas_de_la_tablet_que_llegaron_con_demora(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->conPin();
        $tablet = asis_dispositivo_crear(self::$pdo, 'Tablet de prueba', self::$usuarioId);
        $enviar = function (string $hora, int $demora, int $n) use ($emp, $tablet): void {
            $momento = strtotime($this->dia(0) . ' ' . $hora);
            [$estado] = asis_recibir_marca(self::$pdo, $tablet, [
                'uuid' => '3f2b8c1e-5a4d-4e7b-9c10-0d6a7b8e9f0' . $n, 'empleado_id' => $emp['id'],
                'momento_ms' => $momento * 1000, 'pin_hash' => asis_pin_hash('48215', self::SAL),
            ], (float)($momento + $demora));
            $this->assertSame(200, $estado);
        };
        $enviar('08:00', 7200, 1);    // la tablet estuvo dos horas sin internet
        $enviar('17:00', 2, 2);
        $enviar('19:00', 3600, 3);    // llegó tarde, pero el administrador la anula: no hay nada que revisar
        $this->marcar($emp, 1, '08:00');
        $st = self::$pdo->prepare('SELECT id FROM asis_marcas WHERE empleado_id = ? AND momento = ?');
        $st->execute([$emp['id'], $this->dia(0) . ' 19:00:00']);
        asis_anular_marca(self::$pdo, (int)$st->fetchColumn(), 'Toque por error', self::$usuarioId);

        $fila = $this->filaSemana($emp);

        $this->assertSame(1, $fila['demoradas']);
        $this->assertSame([7200, 2, 3600], array_column($fila['marcas'][$this->dia(0)], 'demora_seg'));
        $this->assertNull($fila['marcas'][$this->dia(1)][0]['demora_seg'], 'una marca a mano no tiene demora');
    }

    public function test_una_liquidacion_cargada_a_mano_se_muestra_pero_no_cierra_nada(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->conPin();
        $this->marcar($emp, 0, '08:00');
        $cierreId = $this->liquidar($emp, 'manual', '2020-01-01 00:00:00');

        $fila = $this->filaSemana($emp);

        $this->assertSame($cierreId, $fila['manual_id']);
        $this->assertNull($fila['liquidacion_id']);
        $this->assertTrue($fila['editable']);
        $this->assertSame([], $fila['llegaron_tarde']);
    }

    public function test_con_la_semana_cerrada_no_se_edita(): void
    {
        if (!migracion_aplicada(self::$pdo, ESQUEMA_SEMANAS_CERRADAS)) {
            $this->markTestSkipped('Requiere el esquema 006 (semanas cerradas).');
        }
        $this->iniciarSesion('admin');
        $emp = $this->conPin();
        $this->marcar($emp, 0, '08:00');
        self::$pdo->prepare(
            "INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)
             ON DUPLICATE KEY UPDATE estado = 'cerrada', cerrada_por = ?, cerrada_en = NOW()"
        )->execute([$this->lunesDePrueba(), self::$usuarioId, self::$usuarioId]);

        $fila = $this->filaSemana($emp);

        $this->assertSame('cerrada', $fila['situacion']['codigo']);
        $this->assertFalse($fila['editable']);
    }

    // ── Hoy ──────────────────────────────────────────────────────────────────

    public function test_hoy_separa_a_los_que_no_pueden_fichar(): void
    {
        $this->iniciarSesion('admin');
        $adentro = $this->conPin();
        $ausente = $this->conPin('73019');
        $sinPin = $this->crearEmpleado();
        $baja = $this->conPin('90517');
        $this->inactivar($baja);
        $this->marcar($adentro, 2, '08:03');

        $resumen = asis_resumen_hoy(self::$pdo, $this->dia(2));
        $porId = array_column($resumen['empleados'], null, 'id');

        $this->assertSame('trabajando', $porId[$adentro['id']]['situacion']['codigo']);
        $this->assertSame('08:03', $porId[$adentro['id']]['jornada']['entrada_real']);
        $this->assertSame('sin_fichar', $porId[$ausente['id']]['situacion']['codigo']);
        $this->assertArrayNotHasKey($sinPin['id'], $porId);
        $this->assertContains($sinPin['nombre'], $resumen['sin_pin']);
        $this->assertArrayNotHasKey($baja['id'], $porId);
        $this->assertNotContains($baja['nombre'], $resumen['sin_pin']);
    }

    // ── Ajustes ──────────────────────────────────────────────────────────────

    public function test_guardar_el_horario_queda_auditado_y_no_repite_si_no_cambia(): void
    {
        $this->iniciarSesion('admin');
        self::$pdo->exec('DELETE FROM asis_config');
        $antes = $this->auditorias('editar_horario');
        $nuevo = ['hora_entrada' => '07:30', 'hora_salida' => '16:30', 'tolerancia_min' => 10];

        $this->assertTrue(asis_config_guardar(self::$pdo, $nuevo));
        $this->assertSame($nuevo, asis_config(self::$pdo));
        $this->assertFalse(asis_config_guardar(self::$pdo, $nuevo));
        $this->assertSame($antes + 1, $this->auditorias('editar_horario'));
    }

    public function test_una_tablet_que_no_se_conecta_queda_senalada(): void
    {
        $this->iniciarSesion('admin');
        $nunca = asis_dispositivo_crear(self::$pdo, 'Nunca conectada', self::$usuarioId);
        $reciente = asis_dispositivo_crear(self::$pdo, 'Recién conectada', self::$usuarioId);
        $vieja = asis_dispositivo_crear(self::$pdo, 'Callada', self::$usuarioId);
        $baja = asis_dispositivo_crear(self::$pdo, 'De baja', self::$usuarioId);
        asis_dispositivo_autenticar(self::$pdo, $reciente['token']);
        self::$pdo->prepare('UPDATE asis_dispositivos SET ultimo_contacto = NOW() - INTERVAL 10 MINUTE WHERE id = ?')->execute([$vieja['id']]);
        asis_dispositivo_baja(self::$pdo, $baja['id'], self::$usuarioId);

        $porId = array_column(asis_tablets(self::$pdo), null, 'id');

        $this->assertTrue($porId[$nunca['id']]['callada']);
        $this->assertNull($porId[$nunca['id']]['sin_contacto_seg']);
        $this->assertFalse($porId[$reciente['id']]['callada']);
        $this->assertTrue($porId[$vieja['id']]['callada']);
        $this->assertGreaterThanOrEqual(600, $porId[$vieja['id']]['sin_contacto_seg']);
        $this->assertFalse($porId[$baja['id']]['activo']);
        $this->assertFalse($porId[$baja['id']]['callada'], 'una tablet de baja no tiene que avisar nada');
    }

    // ── PIN ──────────────────────────────────────────────────────────────────

    public function test_el_pin_tiene_que_ser_valido_y_no_usarlo_otro(): void
    {
        $duenio = $this->conPin('48215');
        $otro = $this->crearEmpleado();

        $errores = [];
        $this->assertNull(asis_pin_para_empleado(self::$pdo, $otro['id'], '48215', $errores));
        $this->assertStringContainsString('ya lo usa', implode(' ', $errores));

        $errores = [];
        $this->assertSame(asis_pin_hash('48215', self::SAL), asis_pin_para_empleado(self::$pdo, $duenio['id'], '48215', $errores));
        $this->assertSame([], $errores, 'volver a cargar el propio PIN no es un error');

        $errores = [];
        $this->assertNull(asis_pin_para_empleado(self::$pdo, $otro['id'], '11111', $errores));
        $this->assertNotSame([], $errores);
    }

    public function test_sin_la_sal_no_se_cargan_pin(): void
    {
        $errores = [];
        $_ENV['ASIS_PIN_SALT'] = '';
        try {
            $this->expectException(RuntimeException::class);
            asis_pin_para_empleado(self::$pdo, 0, '48215', $errores);
        } finally {
            $_ENV['ASIS_PIN_SALT'] = self::SAL;
        }
    }
}
