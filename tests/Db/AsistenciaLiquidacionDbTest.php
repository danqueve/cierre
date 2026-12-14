<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../includes/consolidar.php';

/**
 * Liquidar desde los fichajes sobre la base real (esquema 008), dentro de una transacción que se revierte.
 * Las semanas son de 2099 (o de enero de 2024 para el cierre semanal) y los empleados se crean en la prueba.
 */
final class AsistenciaLiquidacionDbTest extends TestCase
{
    use ConexionDb;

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

    private function marcar(array $emp, int $dia, string $hora): int
    {
        return asis_agregar_marca_manual(self::$pdo, $emp['id'], $this->dia($dia), $hora, 'Carga de prueba', self::$usuarioId, self::AHORA);
    }

    /** Lunes 08:00–17:00 (9 h) y martes 08:00–12:00 (4 h). Las marcas quedan como recibidas hace años. */
    private function empleadoConSemana(): array
    {
        $emp = $this->crearEmpleado();
        $this->marcar($emp, 0, '08:00');
        $this->marcar($emp, 0, '17:00');
        $this->marcar($emp, 1, '08:03');
        $this->marcar($emp, 1, '12:00');
        self::$pdo->prepare("UPDATE asis_marcas SET recibido_en = '2019-01-01 08:00:00' WHERE empleado_id = ?")->execute([$emp['id']]);
        return $emp;
    }

    private function importes(array $cambios = []): array
    {
        return $cambios + ['valor_hora' => 1000.0, 'extras' => 0.0, 'extras_concepto' => '', 'descuento' => 0.0, 'descuento_concepto' => ''];
    }

    private function liquidar(array $emp, array $cambios = []): int
    {
        $huella = asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), self::HOY)['huella'];
        return asis_liquidar(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->importes($cambios), $huella, self::$usuarioId, self::HOY);
    }

    private function cierre(int $id): array
    {
        $st = self::$pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch();
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function horarios(int $cierreId): array
    {
        $st = self::$pdo->prepare('SELECT dia_semana, hora_entrada, hora_salida FROM detalles_diarios WHERE cierre_id = ? ORDER BY dia_semana');
        $st->execute([$cierreId]);
        $salida = [];
        foreach ($st->fetchAll() as $d) {
            $salida[$d['dia_semana']] = [$d['hora_entrada'], $d['hora_salida']];
        }
        return $salida;
    }

    private function cargarAMano(array $emp): int
    {
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, creado_por)
             VALUES ('jornal', ?, ?, ?, 1000, 0, 0, ?)"
        )->execute([$emp['nombre'], $emp['id'], $this->lunesDePrueba(), self::$usuarioId]);
        return (int)self::$pdo->lastInsertId();
    }

    private function filaSemana(array $emp, string $hoy = self::HOY): ?array
    {
        foreach (asis_resumen_semana(self::$pdo, $this->lunesDePrueba(), $hoy) as $fila) {
            if ($fila['id'] === $emp['id']) {
                return $fila;
            }
        }
        return null;
    }

    private function falla(callable $accion, string $mensaje): void
    {
        // fail() va afuera del try: la excepción de PHPUnit también es RuntimeException y el catch se la tragaría
        try {
            $accion();
        } catch (RuntimeException | \InvalidArgumentException $e) {
            $this->assertStringContainsString($mensaje, $e->getMessage());
            return;
        }
        $this->fail('Tenía que fallar con: ' . $mensaje);
    }

    // ── liquidar ─────────────────────────────────────────────────────────────

    public function test_liquidar_crea_el_jornal_con_los_horarios_fichados_y_cierra_las_marcas(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();

        $id = $this->liquidar($emp, ['extras' => 500.0, 'extras_concepto' => 'Premio', 'descuento' => 200.0, 'descuento_concepto' => 'Adelanto']);

        $c = $this->cierre($id);
        $this->assertSame(['jornal', 'fichaje', $emp['nombre'], $this->lunesDePrueba()], [$c['tipo'], $c['origen'], $c['zona'], $c['fecha_inicio']]);
        $this->assertSame([1000.0, 500.0, 'Premio', 200.0, 'Adelanto'], [
            (float)$c['valor_hora'], (float)$c['saldo_favor'], $c['saldo_concepto'], (float)$c['descuento_creditos'], $c['descuento_creditos_concepto'],
        ]);
        $this->assertNotNull($c['liquidado_en']);
        // El martes llegó 08:03, dentro de la tolerancia: se paga desde las 08:00
        $this->assertSame(['LUNES' => ['08:00:00', '17:00:00'], 'MARTES' => ['08:00:00', '12:00:00']], $this->horarios($id));

        $st = self::$pdo->prepare("SELECT COUNT(*) FROM auditoria WHERE accion = 'crear_cierre' AND entidad_id = ?");
        $st->execute([$id]);
        $this->assertSame(1, (int)$st->fetchColumn());

        $this->falla(fn() => $this->marcar($emp, 2, '08:00'), 'ya está liquidada');
    }

    public function test_solo_se_liquida_desde_el_sabado(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();

        $this->falla(fn() => asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->dia(4)), 'desde el sábado');
        $this->assertNotEmpty(asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->dia(5))['detalles']);
    }

    public function test_no_se_liquida_una_semana_con_algo_por_corregir(): void
    {
        $this->iniciarSesion('admin');
        $sinMarcas = $this->crearEmpleado();
        $sinSalida = $this->empleadoConSemana();
        $this->marcar($sinSalida, 2, '08:00');

        $preparar = fn(array $e) => asis_preparar_liquidacion(self::$pdo, $e['id'], $this->lunesDePrueba(), self::HOY);
        $this->falla(fn() => $preparar($sinMarcas), 'sin marcas');
        $this->falla(fn() => $preparar($sinSalida), 'falta corregir 1 día');
        $this->falla(fn() => asis_preparar_liquidacion(self::$pdo, $sinSalida['id'], $this->dia(1), self::HOY), 'lunes');
    }

    public function test_no_se_liquida_dos_veces_ni_encima_de_una_carga_a_mano(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $aMano = $this->empleadoConSemana();
        $this->cargarAMano($aMano);
        $huella = asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), self::HOY)['huella'];
        $this->liquidar($emp);

        $this->falla(fn() => asis_liquidar(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->importes(), $huella, self::$usuarioId, self::HOY), 'ya está liquidado');
        $this->falla(fn() => $this->liquidar($aMano), 'cargada a mano');
    }

    public function test_no_se_liquida_una_semana_cerrada(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $huella = asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), self::HOY)['huella'];
        // La fila de la semana ya existe (la crea la carga de marcas, al tomar el candado)
        self::$pdo->prepare("UPDATE semanas_estado SET estado = 'cerrada', cerrada_por = ?, cerrada_en = NOW() WHERE fecha_inicio = ?")
            ->execute([self::$usuarioId, $this->lunesDePrueba()]);

        $this->falla(fn() => asis_liquidar(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->importes(), $huella, self::$usuarioId, self::HOY), 'cerrada');
    }

    public function test_si_las_marcas_cambiaron_con_el_formulario_abierto_no_se_liquida(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $huella = asis_preparar_liquidacion(self::$pdo, $emp['id'], $this->lunesDePrueba(), self::HOY)['huella'];
        $this->marcar($emp, 2, '08:00');
        $this->marcar($emp, 2, '17:00');

        $this->falla(fn() => asis_liquidar(self::$pdo, $emp['id'], $this->lunesDePrueba(), $this->importes(), $huella, self::$usuarioId, self::HOY), 'cambiaron');
        $this->assertNull(asis_liquidacion_por_fichaje(self::$pdo, $emp['id'], $this->lunesDePrueba()));
    }

    public function test_hace_falta_el_valor_hora_y_no_van_importes_negativos(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();

        $this->falla(fn() => $this->liquidar($emp, ['valor_hora' => 0.0]), 'valor hora');
        $this->falla(fn() => $this->liquidar($emp, ['descuento' => -1.0]), 'negativos');
    }

    public function test_anular_libera_las_marcas_y_se_puede_volver_a_liquidar(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $primera = $this->liquidar($emp);
        anular_cierre(self::$pdo, $primera, $this->versionDelCierre($primera), 'Faltaba cargar un día trabajado');

        $this->marcar($emp, 2, '08:00');
        $this->marcar($emp, 2, '10:00');
        $segunda = $this->liquidar($emp);

        $this->assertNotSame($primera, $segunda);
        $this->assertCount(3, $this->horarios($segunda));
    }

    public function test_restaurar_avisa_si_las_marcas_cambiaron_despues_de_anular(): void
    {
        $this->iniciarSesion('admin');
        $sinCambios = $this->empleadoConSemana();
        $conMarcaNueva = $this->empleadoConSemana();
        $conAnulada = $this->empleadoConSemana();
        $anulados = [];
        foreach ([$sinCambios, $conMarcaNueva, $conAnulada] as $i => $emp) {
            $anulados[$i] = $this->liquidar($emp);
            anular_cierre(self::$pdo, $anulados[$i], $this->versionDelCierre($anulados[$i]), 'Anulada para la prueba');
        }
        $this->marcar($conMarcaNueva, 2, '08:00');
        $st = self::$pdo->prepare('SELECT id FROM asis_marcas WHERE empleado_id = ? ORDER BY momento LIMIT 1');
        $st->execute([$conAnulada['id']]);
        asis_anular_marca(self::$pdo, (int)$st->fetchColumn(), 'Toque por error', self::$usuarioId);

        $this->assertFalse(asis_marcas_cambiadas_desde_anulacion(self::$pdo, $anulados[0]));
        $this->assertTrue(asis_marcas_cambiadas_desde_anulacion(self::$pdo, $anulados[1]));
        $this->assertTrue(asis_marcas_cambiadas_desde_anulacion(self::$pdo, $anulados[2]));
    }

    // ── cambiar importes ─────────────────────────────────────────────────────

    public function test_se_pueden_cambiar_los_importes_pero_no_los_horarios(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $id = $this->liquidar($emp);
        $horarios = $this->horarios($id);
        $version = $this->versionDelCierre($id);

        asis_editar_liquidacion(self::$pdo, $id, $version, $this->importes(['valor_hora' => 1200.0, 'descuento' => 300.0, 'descuento_concepto' => 'Adelanto']), self::$usuarioId);

        $c = $this->cierre($id);
        $this->assertSame([1200.0, 300.0, 'fichaje', $version + 1], [(float)$c['valor_hora'], (float)$c['descuento_creditos'], $c['origen'], (int)$c['version']]);
        $this->assertSame($horarios, $this->horarios($id));
        $this->falla(fn() => asis_editar_liquidacion(self::$pdo, $id, $version, $this->importes(), self::$usuarioId), 'cambió');
    }

    public function test_una_carga_a_mano_no_se_edita_como_fichaje(): void
    {
        $this->iniciarSesion('admin');
        $id = $this->cargarAMano($this->crearEmpleado());

        $this->falla(fn() => asis_editar_liquidacion(self::$pdo, $id, 0, $this->importes(), self::$usuarioId), 'inexistente');
    }

    // ── pantallas ────────────────────────────────────────────────────────────

    public function test_la_semana_dice_quien_se_puede_liquidar_y_muestra_lo_que_se_pago(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $aMano = $this->empleadoConSemana();
        $this->cargarAMano($aMano);

        $this->assertTrue($this->filaSemana($emp)['liquidable']);
        $this->assertFalse($this->filaSemana($emp, $this->dia(4))['liquidable'], 'antes del sábado no');
        $this->assertFalse($this->filaSemana($aMano)['liquidable'], 'ya tiene una cargada a mano');
        $this->assertNull($this->filaSemana($emp)['liquidado']);

        $this->liquidar($emp);
        // Cambia el horario: lo ya pagado no se mueve
        asis_config_guardar(self::$pdo, ['hora_entrada' => '07:00', 'hora_salida' => '17:00', 'tolerancia_min' => 0]);
        $fila = $this->filaSemana($emp);

        $this->assertFalse($fila['liquidable']);
        $this->assertSame(13 * 60, $fila['liquidado']['minutos']);
        $this->assertSame('08:00', $fila['liquidado']['dias']['MARTES']['entrada']);
    }

    // ── prueba en paralelo ───────────────────────────────────────────────────

    public function test_la_carga_a_mano_de_quienes_fichan_se_puede_apagar(): void
    {
        $this->iniciarSesion('admin');
        self::$pdo->exec("DELETE FROM asis_config WHERE clave = 'carga_manual'");
        $cambios = fn(): int => (int)self::$pdo->query("SELECT COUNT(*) FROM auditoria WHERE accion = 'editar_carga_manual'")->fetchColumn();
        $antes = $cambios();

        $this->assertTrue(asis_carga_manual_permitida(self::$pdo), 'por defecto se puede: empieza en paralelo');
        $this->assertFalse(asis_carga_manual_guardar(self::$pdo, true));
        $this->assertTrue(asis_carga_manual_guardar(self::$pdo, false));
        $this->assertFalse(asis_carga_manual_permitida(self::$pdo));
        $this->assertTrue(asis_carga_manual_guardar(self::$pdo, true));
        $this->assertTrue(asis_carga_manual_permitida(self::$pdo));
        $this->assertSame(2, $cambios() - $antes);
    }

    public function test_sabe_quien_ficho_en_cada_semana(): void
    {
        $this->iniciarSesion('admin');
        $emp = $this->empleadoConSemana();
        $anulado = $this->crearEmpleado();
        asis_anular_marca(self::$pdo, $this->marcar($anulado, 0, '08:00'), 'Toque por error', self::$usuarioId);

        $this->assertTrue(asis_ficho_en_semana(self::$pdo, $emp['id'], $this->dia(3)));
        $this->assertFalse(asis_ficho_en_semana(self::$pdo, $emp['id'], sumar_dias($this->lunesDePrueba(), 7)));
        $this->assertFalse(asis_ficho_en_semana(self::$pdo, $anulado['id'], $this->lunesDePrueba()));

        $ficharon = asis_fichajes_recientes(self::$pdo, $this->lunesDePrueba())[$this->lunesDePrueba()];
        $this->assertContains($emp['id'], $ficharon);
        $this->assertNotContains($anulado['id'], $ficharon);
    }

    // ── cierre de semana ─────────────────────────────────────────────────────

    public function test_no_se_puede_cerrar_una_semana_con_fichajes_sin_liquidar(): void
    {
        $this->iniciarSesion('admin');
        $lunes = '2024-01-08';   // una semana vieja, sin datos reales
        $emp = $this->crearEmpleado();
        $this->assertFalse(checklist_cierre_semana(self::$pdo, $lunes)['bloqueada'], 'la semana de prueba tiene que estar limpia');

        $marcar = fn(string $hora) => asis_agregar_marca_manual(self::$pdo, $emp['id'], $lunes, $hora, 'Carga de prueba', self::$usuarioId);
        $marcar('08:00');
        $marcar('17:00');
        // Otro empleado con una marca anulada: no cuenta como pendiente
        $otro = $this->crearEmpleado();
        $anulada = asis_agregar_marca_manual(self::$pdo, $otro['id'], $lunes, '09:00', 'Carga de prueba', self::$usuarioId);
        asis_anular_marca(self::$pdo, $anulada, 'Toque por error', self::$usuarioId);

        $lista = checklist_cierre_semana(self::$pdo, $lunes);
        $this->assertTrue($lista['bloqueada']);
        $this->assertSame([['id' => $emp['id'], 'nombre' => $emp['nombre']]], $lista['fichajes_sin_liquidar']);

        $huella = asis_preparar_liquidacion(self::$pdo, $emp['id'], $lunes)['huella'];
        asis_liquidar(self::$pdo, $emp['id'], $lunes, $this->importes(), $huella, self::$usuarioId);

        $lista = checklist_cierre_semana(self::$pdo, $lunes);
        $this->assertSame([], $lista['fichajes_sin_liquidar']);
        $this->assertFalse($lista['bloqueada']);
    }

    // ── caracterización ──────────────────────────────────────────────────────

    public function test_liquidar_por_fichaje_da_lo_mismo_que_cargar_los_mismos_horarios_a_mano(): void
    {
        $this->iniciarSesion('admin');
        $porFichaje = $this->empleadoConSemana();
        $porMano = $this->crearEmpleado();
        $idFichaje = $this->liquidar($porFichaje, ['extras' => 700.0, 'extras_concepto' => 'Premio']);

        $idMano = $this->cargarAMano($porMano);
        self::$pdo->prepare("UPDATE cierres_semanales SET saldo_favor = 700, saldo_concepto = 'Premio' WHERE id = ?")->execute([$idMano]);
        $st = self::$pdo->prepare('INSERT INTO detalles_diarios (cierre_id, dia_semana, hora_entrada, hora_salida, cruza_medianoche) VALUES (?, ?, ?, ?, 0)');
        $st->execute([$idMano, 'LUNES', '08:00', '17:00']);
        $st->execute([$idMano, 'MARTES', '08:00', '12:00']);

        // Los días quedan guardados igual, columna por columna
        $this->assertSame(snapshot_cierre(self::$pdo, $idMano)['dias'], snapshot_cierre(self::$pdo, $idFichaje)['dias']);

        // Y el reporte mensual (pantalla y CSV) da las mismas cifras para los dos
        [$anio, $mes] = [(int)substr($this->lunesDePrueba(), 0, 4), (int)substr($this->lunesDePrueba(), 5, 2)];
        $filas = [];
        foreach (armar_reporte_jornales(self::$pdo, ['mes' => $mes, 'anio' => $anio])['desglose']['filas'] as $fila) {
            $filas[$fila['clave']] = array_diff_key($fila, ['clave' => 1]);
        }
        $this->assertSame($filas[$porMano['nombre']], $filas[$porFichaje['nombre']]);
        $this->assertSame(13 * 60, $filas[$porFichaje['nombre']]['minutos']);
        $this->assertSame(13700.0, $filas[$porFichaje['nombre']]['total']);
    }
}
