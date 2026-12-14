<?php

declare(strict_types=1);

namespace Tests\Db;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Cierre y reapertura de semanas sobre la base real (esquema 006), dentro de una transacción que se revierte.
 */
final class SemanasDbTest extends TestCase
{
    use ConexionDb;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(ESQUEMA_SEMANAS_CERRADAS);
    }

    public function test_una_semana_cerrada_no_admite_cambios_y_solo_se_reabre_con_motivo(): void
    {
        $this->iniciarSesion('admin');
        $lunes = $this->lunesDePrueba();
        self::$pdo->prepare("INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)")
            ->execute([$lunes, self::$usuarioId]);

        try {
            exigir_semana_abierta(self::$pdo, sumar_dias($lunes, 3));   // cualquier día de la semana
            $this->fail('Una semana cerrada no debería admitir cambios.');
        } catch (RuntimeException $e) {
            // Texto completo: la excepción de fail() también es RuntimeException y su mensaje dice "cerrada"
            $this->assertStringContainsString('La semana está cerrada', $e->getMessage());
        }

        try {
            reabrir_semana(self::$pdo, $lunes, 1, 'corregir');
            $this->fail('El motivo corto debería rechazarse.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('10 y 255', $e->getMessage());
        }
        $this->assertTrue(semana_esta_cerrada(self::$pdo, $lunes), 'sigue cerrada');

        reabrir_semana(self::$pdo, $lunes, 1, 'Corrección de un horario cargado por error');
        $this->assertFalse(semana_esta_cerrada(self::$pdo, $lunes));
        exigir_semana_abierta(self::$pdo, $lunes);   // ya no lanza

        $auditoria = self::$pdo->query("SELECT accion FROM auditoria WHERE accion = 'reabrir_semana' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('reabrir_semana', $auditoria);
    }

    public function test_reabrir_con_una_version_vieja_se_rechaza(): void
    {
        $this->iniciarSesion('admin');
        $lunes = $this->lunesDePrueba();
        self::$pdo->prepare("INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)")
            ->execute([$lunes, self::$usuarioId]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cambió');
        reabrir_semana(self::$pdo, $lunes, 0, 'Motivo válido de prueba');
    }

    public function test_no_se_puede_cerrar_una_semana_que_todavia_no_termino(): void
    {
        $this->iniciarSesion('admin');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No se puede cerrar');
        cerrar_semana(self::$pdo, $this->lunesDePrueba(), 0);
    }

    // ── Zonas sin actividad: no bloquean, se confirman y queda auditado ──────

    private function exigirRendiciones(): void
    {
        if (esquema_version(self::$pdo) < ESQUEMA_RENDICIONES) {
            $this->markTestSkipped('Requiere el esquema 007 (rendiciones).');
        }
    }

    /** Último evento de auditoría de una acción, con 'antes' y 'despues' ya decodificados. */
    private function ultimoEvento(string $accion): array
    {
        $st = self::$pdo->prepare('SELECT * FROM auditoria WHERE accion = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$accion]);
        $fila = $st->fetch();
        $this->assertIsArray($fila, "No quedó registrado $accion");
        $fila['despues'] = json_decode((string)$fila['despues'], true);
        return $fila;
    }

    public function test_las_zonas_sin_cierre_no_bloquean_pero_exigen_confirmacion(): void
    {
        $this->exigirRendiciones();
        $this->iniciarSesion('admin');
        $zona = $this->crearZona();   // activa y sin cierre en la semana de prueba
        $lunes = '2020-01-13';

        $checklist = checklist_cierre_semana(self::$pdo, $lunes);

        $this->assertContains($zona['nombre'], array_column($checklist['zonas_faltantes'], 'nombre'));
        $this->assertTrue($checklist['requiere_confirmar_zonas']);
        $this->assertFalse($checklist['bloqueada'], 'las zonas sin actividad ya no bloquean el cierre');
    }

    public function test_sin_confirmar_las_zonas_la_semana_no_se_cierra(): void
    {
        $this->exigirRendiciones();
        $this->iniciarSesion('admin');
        $this->crearZona();
        $lunes = '2020-01-13';

        try {
            cerrar_semana(self::$pdo, $lunes, 0);
            $this->fail('Con zonas sin cierre hay que confirmar que no tuvieron actividad.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('zonas activas sin cierre', $e->getMessage());
        }
        $this->assertFalse(semana_esta_cerrada(self::$pdo, $lunes), 'sin confirmación la semana sigue abierta');
    }

    public function test_confirmando_las_zonas_la_semana_se_cierra_y_las_zonas_quedan_en_la_auditoria(): void
    {
        $this->exigirRendiciones();
        $this->iniciarSesion('admin');
        $zona = $this->crearZona();
        $lunes = '2020-01-13';

        cerrar_semana(self::$pdo, $lunes, 0, true);

        $this->assertTrue(semana_esta_cerrada(self::$pdo, $lunes));
        $evento = $this->ultimoEvento('cerrar_semana');
        $this->assertContains($zona['nombre'], $evento['despues']['zonas_sin_actividad_confirmadas']);
        $this->assertStringContainsString('zonas sin actividad confirmadas', (string)$evento['motivo']);
        $this->assertStringContainsString($zona['nombre'], (string)$evento['motivo']);
    }

    public function test_sin_zonas_pendientes_la_semana_se_cierra_sin_confirmar_y_sin_rastro_de_zonas(): void
    {
        $this->exigirRendiciones();
        $this->iniciarSesion('admin');
        self::$pdo->exec('UPDATE zonas SET activo = 0');   // dentro de la transacción de la prueba: se revierte
        $lunes = '2020-01-20';

        $this->assertFalse(checklist_cierre_semana(self::$pdo, $lunes)['requiere_confirmar_zonas']);
        cerrar_semana(self::$pdo, $lunes, 0);

        $this->assertTrue(semana_esta_cerrada(self::$pdo, $lunes));
        $evento = $this->ultimoEvento('cerrar_semana');
        $this->assertArrayNotHasKey('zonas_sin_actividad_confirmadas', $evento['despues']);
        $this->assertSame('Checklist completo', $evento['motivo']);
    }

    public function test_un_horario_sospechoso_sigue_bloqueando_aunque_se_confirmen_las_zonas(): void
    {
        $this->exigirRendiciones();
        $this->iniciarSesion('admin');
        $lunes = '2020-02-03';
        $this->crearJornalConTurno($lunes, 'LUNES', '08:00', '05:00', true);   // 21 h

        $this->assertTrue(checklist_cierre_semana(self::$pdo, $lunes)['bloqueada']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No se puede cerrar');
        cerrar_semana(self::$pdo, $lunes, 0, true);
    }

    // ── Turno máximo: 20 horas ───────────────────────────────────────────────

    private function crearJornalConTurno(string $lunes, string $dia, string $entrada, string $salida, bool $cruza): int
    {
        $nombre = '__phpunit_' . bin2hex(random_bytes(4));
        self::$pdo->prepare('INSERT INTO empleados (nombre, valor_hora, es_administrativo, activo) VALUES (?, 1000, 0, 1)')->execute([$nombre]);
        $empleadoId = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales
                (tipo, zona, empleado_id, fecha_inicio, saldo_favor, descuento_creditos, valor_hora, porcentaje_comision, vigente, version)
             VALUES ('jornal', ?, ?, ?, 0, 0, 1000, 0, 1, 0)"
        )->execute([$nombre, $empleadoId, $lunes]);
        $id = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare(
            'INSERT INTO detalles_diarios (cierre_id, dia_semana, hora_entrada, hora_salida, cruza_medianoche) VALUES (?, ?, ?, ?, ?)'
        )->execute([$id, $dia, $entrada, $salida, $cruza ? 1 : 0]);
        return $id;
    }

    public function test_un_turno_de_20_horas_no_es_sospechoso(): void
    {
        $lunes = '2020-02-10';
        $this->crearJornalConTurno($lunes, 'LUNES', '08:00', '04:00', true);   // exactamente 20 h

        $this->assertSame([], checklist_cierre_semana(self::$pdo, $lunes)['horarios_sospechosos']);
    }

    public function test_un_turno_de_mas_de_20_horas_si_es_sospechoso_y_dice_el_limite(): void
    {
        $lunes = '2020-02-17';
        $id = $this->crearJornalConTurno($lunes, 'MARTES', '08:00', '04:01', true);   // 20 h 1 min

        $sospechosos = checklist_cierre_semana(self::$pdo, $lunes)['horarios_sospechosos'];
        $this->assertCount(1, $sospechosos);
        $this->assertSame($id, $sospechosos[0]['cierre_id']);
        $this->assertSame('El turno supera 20 horas', $sospechosos[0]['motivo']);
    }

    public function test_un_horario_incompleto_sigue_marcandose(): void
    {
        $lunes = '2020-02-24';
        $this->crearJornalConTurno($lunes, 'JUEVES', '22:00', '06:00', false);   // salida anterior sin marcar el cruce

        $sospechosos = checklist_cierre_semana(self::$pdo, $lunes)['horarios_sospechosos'];
        $this->assertCount(1, $sospechosos);
        $this->assertStringContainsString('incompleto', $sospechosos[0]['motivo']);
    }
}
