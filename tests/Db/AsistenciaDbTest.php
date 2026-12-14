<?php

declare(strict_types=1);

namespace Tests\Db;

use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Asistencia sobre la base real (esquema 008), dentro de una transacción que se revierte.
 * Las semanas son de 2099 y los empleados se crean en la prueba: nunca se mezclan con datos reales.
 */
final class AsistenciaDbTest extends TestCase
{
    use ConexionDb;

    /** Para que las fechas de 2099 no cuenten como "a futuro". */
    private const AHORA = '2100-01-01 00:00:00';
    private const HOY   = '2100-01-01';

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(ESQUEMA_ASISTENCIA);
    }

    // ── ayudas ───────────────────────────────────────────────────────────────

    private function dia(int $n): string   // 0 = lunes … 5 = sábado de la semana de prueba
    {
        return sumar_dias($this->lunesDePrueba(), $n);
    }

    private function marcar(array $emp, string $fecha, string $hora): int
    {
        return asis_agregar_marca_manual(self::$pdo, $emp['id'], $fecha, $hora, 'Carga de prueba', self::$usuarioId, self::AHORA);
    }

    private function fijarHorario(): void
    {
        self::$pdo->exec("DELETE FROM asis_config");
        self::$pdo->exec("INSERT INTO asis_config (clave, valor) VALUES ('hora_entrada', '08:00'), ('hora_salida', '17:00'), ('tolerancia_min', '5')");
    }

    private function semana(array $emp): array
    {
        return asis_semana_empleado(self::$pdo, $emp['id'], $this->lunesDePrueba(), self::HOY);
    }

    private function liquidar(array $emp, string $origen = 'fichaje'): int
    {
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, creado_por, origen, liquidado_en)
             VALUES ('jornal', ?, ?, ?, 3500, 0, 0, ?, ?, NOW())"
        )->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba(), self::$usuarioId, $origen]);
        return (int)self::$pdo->lastInsertId();
    }

    private function cantidadDeMarcas(int $empleadoId): int
    {
        $st = self::$pdo->prepare('SELECT COUNT(*) FROM asis_marcas WHERE empleado_id = ?');
        $st->execute([$empleadoId]);
        return (int)$st->fetchColumn();
    }

    /** @param callable():mixed $accion */
    private function assertRechaza(callable $accion, string $clase, string $fragmento): void
    {
        try {
            $accion();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($clase, $e, $e->getMessage());
            $this->assertStringContainsStringIgnoringCase($fragmento, $e->getMessage());
            return;
        }
        $this->fail("Tendría que haberse rechazado ($fragmento).");
    }

    // ── marcas cargadas a mano ───────────────────────────────────────────────

    public function test_una_marca_manual_se_guarda_cuenta_en_la_semana_y_queda_auditada(): void
    {
        $this->iniciarSesion('admin');
        $this->fijarHorario();
        $emp = $this->crearEmpleado();

        $this->marcar($emp, $this->dia(0), '08:03');
        $id = $this->marcar($emp, $this->dia(0), '17:10');

        $fila = self::$pdo->query("SELECT * FROM asis_marcas WHERE id = $id")->fetch();
        $this->assertSame('manual', $fila['origen']);
        $this->assertSame($this->dia(0) . ' 17:10:00', $fila['momento']);
        $this->assertSame(self::$usuarioId, (int)$fila['usuario_id']);
        $this->assertSame('Carga de prueba', $fila['motivo']);
        $this->assertNull($fila['dispositivo_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $fila['uuid']);

        $semana = $this->semana($emp);
        $this->assertSame(550, $semana['minutos'], '08:03 entra por la tolerancia: se cuenta 08:00 a 17:10');
        $this->assertSame(1, $semana['dias_trabajados']);
        $this->assertTrue($semana['lista']);

        $st = self::$pdo->prepare("SELECT accion, entidad, motivo, despues FROM auditoria WHERE entidad = 'marca' AND entidad_id = ?");
        $st->execute([$id]);
        $audit = $st->fetch();
        $this->assertSame('agregar_marca', $audit['accion']);
        $this->assertSame('Carga de prueba', $audit['motivo']);
        $this->assertStringContainsString($emp['nombre'], (string)$audit['despues']);
    }

    public function test_las_marcas_invalidas_se_rechazan_y_no_dejan_nada(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $inactivo = $this->crearEmpleado();
        self::$pdo->exec('UPDATE empleados SET activo = 0 WHERE id = ' . $inactivo['id']);
        $uid = self::$usuarioId;
        $pdo = self::$pdo;
        $dom = $this->dia(6);

        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, $emp['id'], $dom, '09:00', 'Motivo válido', $uid, self::AHORA), InvalidArgumentException::class, 'domingos');
        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, $emp['id'], $this->dia(1), '09:00', 'Motivo válido', $uid, '2099-01-01 00:00:00'), InvalidArgumentException::class, 'futuro');
        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, $emp['id'], $this->dia(1), '09:00', '', $uid, self::AHORA), InvalidArgumentException::class, 'motivo');
        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, $inactivo['id'], $this->dia(1), '09:00', 'Motivo válido', $uid, self::AHORA), RuntimeException::class, 'empleado activo');
        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, 999999999, $this->dia(1), '09:00', 'Motivo válido', $uid, self::AHORA), RuntimeException::class, 'empleado activo');
        $this->assertRechaza(fn() => asis_agregar_marca_manual($pdo, $emp['id'], $this->dia(1), '09:00', 'Motivo válido', 0, self::AHORA), InvalidArgumentException::class, 'usuario');

        $this->assertSame(0, $this->cantidadDeMarcas($emp['id']));
        $this->assertSame(0, $this->cantidadDeMarcas($inactivo['id']));
    }

    public function test_no_se_repite_una_marca_a_la_misma_hora_pero_si_despues_de_anularla(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $id = $this->marcar($emp, $this->dia(0), '08:00');

        $this->assertRechaza(fn() => $this->marcar($emp, $this->dia(0), '08:00'), RuntimeException::class, 'ya tiene una marca');
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));

        asis_anular_marca(self::$pdo, $id, 'Se cargó por error', self::$usuarioId);
        $this->marcar($emp, $this->dia(0), '08:00');
        $this->assertSame(2, $this->cantidadDeMarcas($emp['id']));
    }

    // ── anular ───────────────────────────────────────────────────────────────

    public function test_anular_una_marca_la_saca_de_la_semana_y_deja_el_antes_y_el_despues_en_la_auditoria(): void
    {
        $this->iniciarSesion('admin');
        $this->fijarHorario();
        $emp = $this->crearEmpleado();
        $this->marcar($emp, $this->dia(0), '08:00');
        $this->marcar($emp, $this->dia(0), '17:00');
        $sobrante = $this->marcar($emp, $this->dia(0), '23:30');
        $this->assertSame(930, $this->semana($emp)['minutos'], 'con el toque de más se pagarían 15 h 30 min');
        $this->assertContains('marca_de_mas', $this->semana($emp)['dias'][$this->dia(0)]['avisos']);

        asis_anular_marca(self::$pdo, $sobrante, '  Toque de más  al irse  ', self::$usuarioId);

        $fila = self::$pdo->query("SELECT * FROM asis_marcas WHERE id = $sobrante")->fetch();
        $this->assertSame(1, (int)$fila['anulada']);
        $this->assertSame('Toque de más al irse', $fila['motivo_anulacion']);
        $this->assertSame(self::$usuarioId, (int)$fila['anulada_por']);
        $this->assertNotNull($fila['anulada_en']);
        $this->assertSame(3, $this->cantidadDeMarcas($emp['id']), 'la marca no se borra');
        $this->assertSame(540, $this->semana($emp)['minutos']);

        $audit = self::$pdo->query("SELECT antes, despues, motivo FROM auditoria WHERE accion = 'anular_marca' AND entidad_id = $sobrante")->fetch();
        $this->assertStringContainsString('"anulada":0', (string)$audit['antes']);
        $this->assertStringContainsString('"anulada":1', (string)$audit['despues']);
        $this->assertSame('Toque de más al irse', $audit['motivo']);
    }

    public function test_anular_exige_motivo_y_una_marca_vigente(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $id = $this->marcar($emp, $this->dia(0), '08:00');
        $pdo = self::$pdo;
        $uid = self::$usuarioId;

        $this->assertRechaza(fn() => asis_anular_marca($pdo, $id, '', $uid), InvalidArgumentException::class, 'motivo');
        $this->assertRechaza(fn() => asis_anular_marca($pdo, $id, 'abc', $uid), InvalidArgumentException::class, 'motivo');
        $this->assertRechaza(fn() => asis_anular_marca($pdo, 999999999, 'No existe esta marca', $uid), RuntimeException::class, 'no existe');

        asis_anular_marca($pdo, $id, 'Motivo de prueba', $uid);
        $this->assertRechaza(fn() => asis_anular_marca($pdo, $id, 'Otra vez la misma', $uid), RuntimeException::class, 'ya estaba anulada');
    }

    // ── el candado ───────────────────────────────────────────────────────────

    public function test_con_la_liquidacion_por_fichaje_vigente_las_marcas_quedan_cerradas_hasta_anularla(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $primera = $this->marcar($emp, $this->dia(0), '08:00');
        $this->marcar($emp, $this->dia(0), '17:00');
        $liq = $this->liquidar($emp);
        $pdo = self::$pdo;
        $uid = self::$usuarioId;

        $this->assertNotNull(asis_liquidacion_por_fichaje($pdo, $emp['id'], $this->lunesDePrueba()));
        $this->assertRechaza(fn() => $this->marcar($emp, $this->dia(1), '08:00'), RuntimeException::class, 'ya está liquidada');
        $this->assertRechaza(fn() => asis_anular_marca($pdo, $primera, 'Quiero corregirla', $uid), RuntimeException::class, 'ya está liquidada');
        $this->assertSame(2, $this->cantidadDeMarcas($emp['id']));

        // Reabrir = anular la liquidación (lo que ya hace la pantalla del historial, con motivo y auditoría)
        anular_cierre($pdo, $liq, $this->versionDelCierre($liq), 'Corrección de horarios ya liquidados');
        $this->assertNull(asis_liquidacion_por_fichaje($pdo, $emp['id'], $this->lunesDePrueba()));

        $this->marcar($emp, $this->dia(1), '08:00');
        asis_anular_marca($pdo, $primera, 'Era un toque equivocado', $uid);
        $this->assertSame(3, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_una_liquidacion_cargada_a_mano_no_cierra_las_marcas(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $this->liquidar($emp, 'manual');

        $this->assertNull(asis_liquidacion_por_fichaje(self::$pdo, $emp['id'], $this->lunesDePrueba()));
        $this->marcar($emp, $this->dia(0), '08:00');
        $this->assertSame(1, $this->cantidadDeMarcas($emp['id']));
    }

    public function test_la_liquidacion_de_un_empleado_o_de_otra_semana_no_cierra_las_marcas_de_otros(): void
    {
        $this->iniciarSesion('admin');
        $a = $this->crearEmpleado();
        $b = $this->crearEmpleado();
        $this->liquidar($a);

        $this->marcar($b, $this->dia(0), '08:00');                              // otro empleado, misma semana
        $this->marcar($a, sumar_dias($this->dia(0), 7), '08:00');                // mismo empleado, semana siguiente
        $this->assertSame(1, $this->cantidadDeMarcas($b['id']));
        $this->assertSame(1, $this->cantidadDeMarcas($a['id']));
    }

    public function test_una_semana_cerrada_no_admite_marcas_hasta_reabrirla(): void
    {
        if (!migracion_aplicada(self::$pdo, ESQUEMA_SEMANAS_CERRADAS)) {
            $this->markTestSkipped('Requiere el esquema 006 (semanas cerradas).');
        }
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $id = $this->marcar($emp, $this->dia(0), '08:00');
        $lunes = $this->lunesDePrueba();
        // Cargar la primera marca ya creó la fila de la semana (abierta): se la cierra
        self::$pdo->prepare("UPDATE semanas_estado SET estado = 'cerrada', cerrada_por = ?, cerrada_en = NOW(), version = 1 WHERE fecha_inicio = ?")
            ->execute([self::$usuarioId, $lunes]);
        $this->assertTrue(semana_esta_cerrada(self::$pdo, $lunes));
        $pdo = self::$pdo;
        $uid = self::$usuarioId;

        $this->assertRechaza(fn() => $this->marcar($emp, $this->dia(0), '17:00'), RuntimeException::class, 'cerrada');
        $this->assertRechaza(fn() => asis_anular_marca($pdo, $id, 'Quiero corregirla', $uid), RuntimeException::class, 'cerrada');

        reabrir_semana($pdo, $lunes, 1, 'Corrección de un horario cargado por error');
        $this->marcar($emp, $this->dia(0), '17:00');
        $this->assertSame(2, $this->cantidadDeMarcas($emp['id']));
    }

    // ── lectura de la semana ─────────────────────────────────────────────────

    public function test_las_marcas_de_la_semana_se_agrupan_por_empleado_y_dia_sin_las_anuladas(): void
    {
        $this->iniciarSesion('admin');
        $a = $this->crearEmpleado();
        $b = $this->crearEmpleado();
        $this->marcar($a, $this->dia(0), '08:00');
        $this->marcar($a, $this->dia(0), '17:00');
        $this->marcar($b, $this->dia(2), '09:00');
        $anulada = $this->marcar($b, $this->dia(2), '09:30');
        asis_anular_marca(self::$pdo, $anulada, 'Toque equivocado', self::$usuarioId);

        $todas = asis_marcas_de_semana(self::$pdo, $this->lunesDePrueba());
        $this->assertSame([$this->dia(0) . ' 08:00:00', $this->dia(0) . ' 17:00:00'], $todas[$a['id']][$this->dia(0)]);
        $this->assertSame([$this->dia(2) . ' 09:00:00'], $todas[$b['id']][$this->dia(2)]);

        $soloB = asis_marcas_de_semana(self::$pdo, $this->lunesDePrueba(), $b['id']);
        $this->assertSame([$b['id']], array_keys($soloB));
    }

    public function test_la_semana_va_del_lunes_a_las_cero_al_domingo_a_las_veintitres_cincuenta_y_nueve(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        $lunes = $this->lunesDePrueba();
        $insert = self::$pdo->prepare(
            "INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id) VALUES (?, ?, ?, 'manual', NOW(), 'borde', ?)"
        );
        foreach ([sumar_dias($lunes, -1) . ' 23:59:59', $lunes . ' 00:00:00', sumar_dias($lunes, 6) . ' 23:59:59', sumar_dias($lunes, 7) . ' 00:00:00'] as $momento) {
            $insert->execute([asis_uuid_v4(), $emp['id'], $momento, self::$usuarioId]);
        }

        $dias = asis_marcas_de_semana(self::$pdo, $lunes, $emp['id'])[$emp['id']];
        $this->assertSame([$lunes, sumar_dias($lunes, 6)], array_keys($dias));
    }

    public function test_el_horario_se_lee_de_la_base_con_valores_por_defecto(): void
    {
        self::$pdo->exec('DELETE FROM asis_config');
        $this->assertSame(ASIS_CONFIG_DEFECTO, asis_config(self::$pdo));

        self::$pdo->exec("INSERT INTO asis_config (clave, valor) VALUES ('hora_entrada', '07:30'), ('hora_salida', '16:30'), ('tolerancia_min', '10')");
        $this->assertSame(['hora_entrada' => '07:30', 'hora_salida' => '16:30', 'tolerancia_min' => 10], asis_config(self::$pdo));
    }

    // ── reglas que impone la propia base ─────────────────────────────────────

    public function test_la_base_no_acepta_marcas_incoherentes(): void
    {
        $emp = $this->crearEmpleado();
        $pdo = self::$pdo;
        $momento = $this->dia(0) . ' 08:00:00';
        $insertar = fn(string $sql, array $p) => $pdo->prepare($sql)->execute($p);

        // La tablet siempre identifica su dispositivo
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en) VALUES (?, ?, ?, 'kiosco', NOW())", [asis_uuid_v4(), $emp['id'], $momento]),
            PDOException::class, 'ck_asis_marca_origen'
        );
        // Una marca a mano siempre dice quién y por qué
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, usuario_id) VALUES (?, ?, ?, 'manual', NOW(), ?)", [asis_uuid_v4(), $emp['id'], $momento, self::$usuarioId]),
            PDOException::class, 'ck_asis_marca_origen'
        );
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo) VALUES (?, ?, ?, 'manual', NOW(), 'sin usuario')", [asis_uuid_v4(), $emp['id'], $momento]),
            PDOException::class, 'ck_asis_marca_origen'
        );
        // Una anulación siempre dice quién, cuándo y por qué
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id, anulada) VALUES (?, ?, ?, 'manual', NOW(), 'm', ?, 1)", [asis_uuid_v4(), $emp['id'], $momento, self::$usuarioId]),
            PDOException::class, 'ck_asis_marca_anulacion'
        );
        // Ni un empleado que no existe, ni un uuid repetido
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id) VALUES (?, 999999999, ?, 'manual', NOW(), 'm', ?)", [asis_uuid_v4(), $momento, self::$usuarioId]),
            PDOException::class, 'fk_asis_marca_empleado'
        );
        $uuid = asis_uuid_v4();
        $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id) VALUES (?, ?, ?, 'manual', NOW(), 'm', ?)", [$uuid, $emp['id'], $momento, self::$usuarioId]);
        $this->assertRechaza(
            fn() => $insertar("INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id) VALUES (?, ?, ?, 'manual', NOW(), 'm', ?)", [$uuid, $emp['id'], $this->dia(1) . ' 08:00:00', self::$usuarioId]),
            PDOException::class, 'uq_asis_marcas_uuid'
        );
    }

    public function test_la_base_no_acepta_una_liquidacion_por_fichaje_que_no_sea_un_jornal_con_fecha(): void
    {
        $zona = $this->crearZona();
        $emp = $this->crearEmpleado();
        $pdo = self::$pdo;

        $this->assertRechaza(
            fn() => $pdo->prepare("INSERT INTO cierres_semanales (tipo, zona, zona_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, porcentaje_comision, origen, liquidado_en) VALUES ('cobranza', ?, ?, ?, 0, 0, 0, 6, 'fichaje', NOW())")
                ->execute([$zona['nombre'], $zona['id'], $this->lunesDePrueba()]),
            PDOException::class, 'ck_cierre_origen'
        );
        $this->assertRechaza(
            fn() => $pdo->prepare("INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, origen) VALUES ('jornal', ?, ?, ?, 3500, 0, 0, 'fichaje')")
                ->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba()]),
            PDOException::class, 'ck_cierre_origen'
        );
    }

    public function test_el_pin_es_unico_pero_muchos_empleados_pueden_no_tener(): void
    {
        $hash = asis_pin_hash('48215', 'sal-de-prueba-0123456789');
        $this->crearEmpleado($hash);
        $this->crearEmpleado();
        $this->crearEmpleado();   // varios sin PIN a la vez: no es un duplicado

        $this->assertRechaza(fn() => $this->crearEmpleado($hash), PDOException::class, 'uq_empleados_pin');
    }

    public function test_el_resto_de_los_cierres_siguen_siendo_manuales_por_defecto(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->crearEmpleado();
        self::$pdo->prepare("INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos) VALUES ('jornal', ?, ?, ?, 3500, 0, 0)")
            ->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba()]);
        $cobranza = $this->crearCobranza();

        $st = self::$pdo->prepare('SELECT origen, liquidado_en FROM cierres_semanales WHERE id IN (?, ?) OR empleado_id = ?');
        $st->execute([$cobranza, $cobranza, $emp['id']]);
        foreach ($st->fetchAll() as $fila) {
            $this->assertSame('manual', $fila['origen']);
            $this->assertNull($fila['liquidado_en']);
        }
    }
}
