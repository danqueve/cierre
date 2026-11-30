<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * Cuadre de los reportes mensuales contra consultas SQL independientes, mes por mes, sobre los datos reales de la
 * base local. Solo lee: no escribe nada. Es la prueba de que "el total del sistema" coincide con "sumar a mano".
 */
final class ReportesDbTest extends TestCase
{
    use ConexionDb;

    private const DIAS_SQL = "FIELD(d.dia_semana, 'LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO')";

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(4);
    }

    /** @return array<int, array{0: int, 1: int}> mes y año, desde el mes del primer cierre hasta el siguiente al último */
    private function mesesConDatos(string $tipo): array
    {
        $fila = self::$pdo->query(
            'SELECT MIN(c.fecha_inicio) AS desde, MAX(c.fecha_inicio) AS hasta FROM cierres_semanales c WHERE ' . sql_tipo(self::$pdo, $tipo)
        )->fetch();
        if (!$fila || $fila['desde'] === null) {
            $this->markTestSkipped('No hay cierres de ' . $tipo . ' en la base local.');
        }
        $meses = [];
        $actual = substr(sumar_dias((string)$fila['desde'], -7), 0, 7) . '-01';
        $fin = substr(sumar_dias((string)$fila['hasta'], 7), 0, 7);
        while (substr($actual, 0, 7) <= $fin) {
            $meses[] = [(int)substr($actual, 5, 2), (int)substr($actual, 0, 4)];
            $actual = fecha_objeto($actual)->modify('first day of next month')->format('Y-m-d');
        }
        return $meses;
    }

    private function sqlFloat(string $sql, string $mesClave): float
    {
        $st = self::$pdo->prepare($sql);
        $st->execute([$mesClave]);
        return (float)$st->fetchColumn();
    }

    private function lunesSql(): string
    {
        return 'DATE_SUB(c.fecha_inicio, INTERVAL WEEKDAY(c.fecha_inicio) DAY)';
    }

    public function test_el_total_por_semana_de_cada_mes_coincide_con_una_consulta_independiente(): void
    {
        $sql = 'SELECT IFNULL(SUM(d.efectivo + d.transferencia), 0)
                  FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
                 WHERE ' . sql_tipo(self::$pdo, 'cobranza') . " AND DATE_FORMAT(" . $this->lunesSql() . ", '%Y-%m') = ?";
        foreach ($this->mesesConDatos('cobranza') as [$mes, $anio]) {
            $reporte = armar_reporte_cobranzas(self::$pdo, ['mes' => $mes, 'anio' => $anio, 'criterio' => 'semana']);
            $this->assertEqualsWithDelta(
                $this->sqlFloat($sql, sprintf('%04d-%02d', $anio, $mes)),
                $reporte['desglose']['totales']['bruto'],
                0.001,
                sprintf('bruto por semana de %02d/%d', $mes, $anio)
            );
        }
    }

    public function test_el_total_por_fecha_de_cobro_de_cada_mes_coincide_con_una_consulta_independiente(): void
    {
        $fecha = 'DATE_ADD(' . $this->lunesSql() . ', INTERVAL (' . self::DIAS_SQL . ' - 1) DAY)';
        $sql = 'SELECT IFNULL(SUM(d.efectivo + d.transferencia), 0)
                  FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
                 WHERE ' . sql_tipo(self::$pdo, 'cobranza') . " AND DATE_FORMAT($fecha, '%Y-%m') = ?";
        foreach ($this->mesesConDatos('cobranza') as [$mes, $anio]) {
            $reporte = armar_reporte_cobranzas(self::$pdo, ['mes' => $mes, 'anio' => $anio, 'criterio' => 'fecha']);
            $this->assertEqualsWithDelta(
                $this->sqlFloat($sql, sprintf('%04d-%02d', $anio, $mes)),
                $reporte['desglose']['totales']['bruto'],
                0.001,
                sprintf('bruto por fecha de cobro de %02d/%d', $mes, $anio)
            );
        }
    }

    public function test_los_dos_criterios_suman_lo_mismo_en_todo_el_periodo_y_las_semanas_compartidas_explican_cada_diferencia(): void
    {
        $totales = ['semana' => ['bruto' => 0.0, 'neto' => 0.0], 'fecha' => ['bruto' => 0.0, 'neto' => 0.0]];
        foreach ($this->mesesConDatos('cobranza') as [$mes, $anio]) {
            $c = armar_reporte_cobranzas(self::$pdo, ['mes' => $mes, 'anio' => $anio])['comparacion'];
            foreach (['semana', 'fecha'] as $criterio) {
                foreach (['bruto', 'neto'] as $campo) {
                    $totales[$criterio][$campo] = redondear($totales[$criterio][$campo] + $c[$criterio][$campo]);
                }
            }
            $explicado = 0.0;
            foreach ($c['compartidas'] as $semana) {
                $explicado = redondear($explicado + $semana['en_este_mes_por_fecha'] - $semana['en_este_mes_por_semana']);
            }
            $this->assertSame($c['diferencia_bruto'], $explicado, sprintf('la diferencia de %02d/%d la explican las semanas compartidas', $mes, $anio));
        }
        $this->assertSame($totales['semana']['bruto'], $totales['fecha']['bruto'], 'lo que sale de un mes entra en otro: el bruto total no cambia');
        $this->assertSame($totales['semana']['neto'], $totales['fecha']['neto'], 'el neto total tampoco');
    }

    public function test_los_jornales_por_empleado_coinciden_con_una_consulta_independiente_de_horas(): void
    {
        $minutos = "CASE
                      WHEN d.hora_entrada IS NULL OR d.hora_salida IS NULL THEN 0
                      WHEN d.hora_salida >= d.hora_entrada THEN (TIME_TO_SEC(d.hora_salida) - TIME_TO_SEC(d.hora_entrada)) / 60
                      WHEN d.cruza_medianoche = 1 THEN (TIME_TO_SEC(d.hora_salida) + 86400 - TIME_TO_SEC(d.hora_entrada)) / 60
                      ELSE 0 END";
        $sql = "SELECT IFNULL(SUM($minutos), 0)
                  FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
                 WHERE " . sql_tipo(self::$pdo, 'jornal') . " AND DATE_FORMAT(" . $this->lunesSql() . ", '%Y-%m') = ?";
        foreach ($this->mesesConDatos('jornal') as [$mes, $anio]) {
            $reporte = armar_reporte_jornales(self::$pdo, ['mes' => $mes, 'anio' => $anio]);
            $this->assertEqualsWithDelta(
                $this->sqlFloat($sql, sprintf('%04d-%02d', $anio, $mes)),
                (float)$reporte['desglose']['totales']['minutos'],
                0.5,
                sprintf('minutos trabajados de %02d/%d', $mes, $anio)
            );
        }
    }

    public function test_la_serie_de_12_semanas_coincide_con_una_consulta_independiente_semana_por_semana(): void
    {
        $ultimo = self::$pdo->query('SELECT MAX(c.fecha_inicio) FROM cierres_semanales c WHERE ' . sql_tipo(self::$pdo, 'cobranza'))->fetchColumn();
        if (!$ultimo) {
            $this->markTestSkipped('No hay cobranzas en la base local.');
        }
        $serie = cargar_serie_semanal(self::$pdo, (string)$ultimo, 12);

        $this->assertCount(12, $serie);
        $st = self::$pdo->prepare(
            'SELECT IFNULL(SUM(d.efectivo + d.transferencia), 0)
               FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
              WHERE ' . sql_tipo(self::$pdo, 'cobranza') . ' AND ' . $this->lunesSql() . ' = ?'
        );
        foreach ($serie as $punto) {
            $st->execute([$punto['lunes']]);
            $this->assertEqualsWithDelta((float)$st->fetchColumn(), $punto['total'], 0.001, 'semana del ' . $punto['lunes']);
        }
        $this->assertSame(semana_lunes((string)$ultimo), end($serie)['lunes'], 'la serie termina en la semana pedida');
    }

    public function test_el_resumen_de_la_semana_coincide_con_la_liquidacion_y_con_las_zonas_cargadas(): void
    {
        $lunes = self::$pdo->query(
            'SELECT MAX(' . $this->lunesSql() . ') FROM cierres_semanales c WHERE ' . sql_tipo(self::$pdo, 'cobranza')
        )->fetchColumn();
        if (!$lunes) {
            $this->markTestSkipped('No hay cobranzas en la base local.');
        }
        $resumen = resumen_semana(self::$pdo, (string)$lunes);

        // Bruto y comisión por una consulta independiente: la comisión se redondea por cierre, como en las liquidaciones
        $st = self::$pdo->prepare(
            'SELECT COUNT(*) AS cierres, IFNULL(SUM(t.bruto), 0) AS bruto, IFNULL(SUM(ROUND(t.bruto * t.pct / 100, 2)), 0) AS comision
               FROM (SELECT c.id, c.porcentaje_comision AS pct, SUM(d.efectivo + d.transferencia) AS bruto
                       FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
                      WHERE ' . sql_tipo(self::$pdo, 'cobranza') . ' AND ' . $this->lunesSql() . ' = ?
                      GROUP BY c.id, c.porcentaje_comision) t'
        );
        $st->execute([$lunes]);
        $esperado = $st->fetch();

        $this->assertSame((int)$esperado['cierres'], $resumen['cierres']);
        $this->assertEqualsWithDelta((float)$esperado['bruto'], $resumen['bruto'], 0.001);
        $this->assertEqualsWithDelta((float)$esperado['comision'], $resumen['comision'], 0.001);

        $activas = (int)self::$pdo->query('SELECT COUNT(*) FROM zonas WHERE activo = 1')->fetchColumn();
        $this->assertLessThanOrEqual($activas, count($resumen['zonas_sin_cierre']));
        $this->assertSame($activas - count($resumen['zonas_sin_cierre']), $resumen['cierres'], 'cada zona activa con cierre cuenta una vez (una semana, un cierre por zona)');
    }

    public function test_los_parametros_del_reporte_se_validan_contra_valores_permitidos(): void
    {
        $r = armar_reporte_cobranzas(self::$pdo, ['mes' => '13', 'anio' => '99999', 'zona' => "'; DROP TABLE x; --", 'criterio' => 'otro']);

        $this->assertSame((int)date('n'), $r['mes'], 'un mes inválido cae en el actual');
        $this->assertSame((int)date('Y'), $r['anio']);
        $this->assertSame('todas', $r['zona'], 'una zona que no está en el catálogo cae en todas');
        $this->assertSame('semana', $r['criterio']);

        $zonas = zonas_para_reporte(self::$pdo);
        if ($zonas) {
            $this->assertSame($zonas[0], armar_reporte_cobranzas(self::$pdo, ['zona' => $zonas[0]])['zona']);
        }
    }
}
