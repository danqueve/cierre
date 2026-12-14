<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Las reglas puras de liquidar desde los fichajes y el CSV de la semana. */
final class AsistenciaLiquidacionTest extends TestCase
{
    public function test_una_semana_se_puede_liquidar_desde_su_sabado(): void
    {
        $this->assertSame('2026-12-12', asis_liquidable_desde('2026-12-07'));
    }

    public function test_la_huella_cambia_con_cualquier_horario_y_no_con_el_orden(): void
    {
        $lunes = ['entrada' => '08:00:00', 'salida' => '17:00:00', 'cruza' => false];
        $martes = ['entrada' => '08:00:00', 'salida' => '12:00:00', 'cruza' => false];
        $huella = asis_huella(['LUNES' => $lunes, 'MARTES' => $martes]);

        $this->assertSame($huella, asis_huella(['MARTES' => $martes, 'LUNES' => $lunes]));
        $this->assertNotSame($huella, asis_huella(['LUNES' => $lunes]), 'falta un día');
        $this->assertNotSame($huella, asis_huella(['LUNES' => ['salida' => '17:01:00'] + $lunes, 'MARTES' => $martes]), 'un minuto de diferencia');
        $this->assertNotSame($huella, asis_huella(['MIERCOLES' => $lunes, 'MARTES' => $martes]), 'mismo horario en otro día');
    }

    public function test_lo_liquidado_sale_de_los_dias_guardados(): void
    {
        $pagado = asis_liquidado_desde_detalles([
            ['dia_semana' => 'LUNES', 'hora_entrada' => '08:00:00', 'hora_salida' => '17:30:00', 'cruza_medianoche' => 0],
            ['dia_semana' => 'MARTES', 'hora_entrada' => '09:15:00', 'hora_salida' => '12:00:00', 'cruza_medianoche' => 0],
            ['dia_semana' => 'MIERCOLES', 'hora_entrada' => '08:00:00', 'hora_salida' => null, 'cruza_medianoche' => 0],
        ]);

        $this->assertSame(570 + 165, $pagado['minutos']);
        $this->assertSame(['LUNES', 'MARTES'], array_keys($pagado['dias']), 'un día incompleto no se pagó');
        $this->assertSame(['entrada' => '08:00', 'salida' => '17:30', 'minutos' => 570], $pagado['dias']['LUNES']);
    }

    // ── CSV ──────────────────────────────────────────────────────────────────

    /** @param array<string, mixed>|null $liquidado */
    private function empleado(array $marcasPorFecha, ?array $liquidado = null, string $situacion = 'Lista para liquidar'): array
    {
        $detalle = [];
        $vigentes = [];
        foreach ($marcasPorFecha as $fecha => $marcas) {
            foreach ($marcas as $m) {
                [$hora, $extra] = [$m[0], $m[1] ?? []];
                $detalle[$fecha][] = $extra + ['hora' => $hora, 'anulada' => false, 'origen' => 'kiosco', 'motivo' => null, 'motivo_anulacion' => null, 'demora_seg' => null];
                if (empty($extra['anulada'])) {
                    $vigentes[$fecha][] = $fecha . ' ' . $hora . ':00';
                }
            }
        }
        return [
            'nombre' => 'Prueba', 'marcas' => $detalle, 'liquidado' => $liquidado,
            'semana' => asis_semana('2026-12-07', $vigentes, ASIS_CONFIG_DEFECTO, '2026-12-14'),
            'situacion' => ['codigo' => 'lista', 'texto' => $situacion],
        ];
    }

    public function test_el_csv_trae_una_fila_por_dia_con_marcas_y_sus_observaciones(): void
    {
        $emp = $this->empleado([
            '2026-12-07' => [['08:30'], ['17:00', ['origen' => 'manual', 'motivo' => 'Se olvidó']], ['19:00', ['anulada' => true, 'motivo_anulacion' => 'Toque por error']]],
        ]);

        $filas = filas_csv_fichajes([$emp], '2026-12-07');

        $this->assertSame(['Semana del', '07/12/2026'], $filas[1]);
        $this->assertCount(5, $filas, 'encabezados y un solo día: los días sin marcas no salen');
        $this->assertSame(
            ['Prueba', '07/12/2026', 'Lunes', '08:30 17:00', '08:30', '17:00', 8.5, 30, '17:00 a mano: Se olvidó. 19:00 anulada: Toque por error', 'Lista para liquidar'],
            $filas[4]
        );
        $this->assertStringContainsString(';8,50;30;', csv_documento($filas), 'las horas van como número para Excel');
    }

    public function test_el_csv_senala_las_marcas_que_llegaron_con_demora(): void
    {
        $emp = $this->empleado([
            '2026-12-07' => [['08:00', ['demora_seg' => 7200]], ['12:00', ['anulada' => true, 'motivo_anulacion' => 'Error', 'demora_seg' => 7200]], ['17:00', ['demora_seg' => 20]]],
        ]);

        $this->assertSame('08:00 llegó con 2 h de demora. 12:00 anulada: Error', filas_csv_fichajes([$emp], '2026-12-07')[4][8]);
    }

    public function test_el_csv_de_un_liquidado_muestra_lo_que_se_pago(): void
    {
        // Se liquidó hasta las 17:00 y después llegó una marca de las 18:00
        $emp = $this->empleado(
            ['2026-12-07' => [['08:00'], ['17:00'], ['18:00']]],
            ['dias' => ['LUNES' => ['entrada' => '08:00', 'salida' => '17:00', 'minutos' => 540]], 'minutos' => 540],
            'Liquidado'
        );

        $fila = filas_csv_fichajes([$emp], '2026-12-07')[4];

        $this->assertSame(['08:00 17:00 18:00', '08:00', '17:00', 9.0], [$fila[3], $fila[4], $fila[5], $fila[6]]);
    }
}
