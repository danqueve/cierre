<?php

declare(strict_types=1);

namespace Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../caracterizacion/entrada.php';

/**
 * Compara includes/calculos.php con la fotografía de los importes que daban las fórmulas anteriores
 * (tests/caracterizacion/snapshot.json, generado con generar.php antes de centralizarlas).
 * Solo lee la base local (SELECT). Los cierres cuyos datos cambiaron desde la fotografía se saltean.
 */
final class CaracterizacionTest extends TestCase
{
    /** Diferencia aceptada: las fórmulas viejas no redondeaban y las nuevas sí (a centavos). */
    private const TOLERANCIA = 0.01;

    private static PDO $pdo;
    private static array $snapshot;

    public static function setUpBeforeClass(): void
    {
        $ruta = __DIR__ . '/../caracterizacion/snapshot.json';
        if (!is_file($ruta)) {
            self::markTestSkipped('Falta tests/caracterizacion/snapshot.json (php tests/caracterizacion/generar.php).');
        }
        self::$snapshot = json_decode((string)file_get_contents($ruta), true);

        $env = [];
        foreach (file(__DIR__ . '/../../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
            if (strpos(trim($linea), '#') === 0 || strpos($linea, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $linea, 2);
            $env[trim($k)] = trim($v);
        }
        self::$pdo = new PDO(
            'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ';dbname=' . ($env['DB_NAME'] ?? 'c2881399_cierres') . ';charset=utf8mb4',
            $env['DB_USER'] ?? 'root',
            $env['DB_PASS'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    public function test_los_importes_de_cada_cierre_no_cambiaron_respecto_de_la_fotografia(): void
    {
        $cabecera = self::$pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ?');
        $detalle  = self::$pdo->prepare("SELECT * FROM detalles_diarios WHERE cierre_id = ? ORDER BY FIELD(dia_semana, 'LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO')");

        $comparados = 0;
        $salteados = 0;
        $diferencias = [];

        foreach (self::$snapshot['cierres'] as $id => $esperado) {
            $cabecera->execute([$id]);
            $cierre = $cabecera->fetch();
            $detalle->execute([$id]);
            $filas = $detalle->fetchAll();

            if (!$cierre || hash_entrada($cierre, $filas) !== $esperado['hash']) {
                $salteados++;   // se eliminó o se corrigió desde la fotografía
                continue;
            }
            $comparados++;

            $obtenido = $esperado['tipo'] === 'jornal'
                ? $this->importesDeJornal($cierre, $filas)
                : $this->importesDeCobranza($cierre, $filas);

            foreach ($obtenido as $campo => $valor) {
                if (abs($valor - $esperado[$campo]) > self::TOLERANCIA) {
                    $diferencias[] = sprintf('cierre %d, %s: antes %s, ahora %s', $id, $campo, $esperado[$campo], $valor);
                }
            }
        }

        $this->assertGreaterThan(0, $comparados, 'No se pudo comparar ningún cierre (¿cambiaron todos los datos?).');
        $this->assertSame([], $diferencias, "Cierres comparados: $comparados, salteados: $salteados");
    }

    private function importesDeCobranza(array $cierre, array $filas): array
    {
        $liq = liquidar_cobranza($filas, $cierre['saldo_favor'], $cierre['descuento_creditos'], $cierre['porcentaje_comision']);

        return [
            'efectivo' => $liq['efectivo'], 'transferencia' => $liq['transferencia'], 'bruto' => $liq['bruto'],
            'gastos' => $liq['gastos'], 'comision' => $liq['comision'],
            'a_cobrar' => $liq['a_cobrar'], 'neto_rendir' => $liq['neto_rendir'],
        ];
    }

    private function importesDeJornal(array $cierre, array $filas): array
    {
        $liq = liquidar_jornal(turnos_desde_detalles($filas), $cierre['valor_hora'], $cierre['saldo_favor'], $cierre['descuento_creditos']);

        // Los minutos se comparan exactos (tolerancia de 0,01 sobre un entero); el importe, a centavos
        return ['minutos' => (float)$liq['minutos'], 'subtotal' => $liq['subtotal'], 'total_pagar' => $liq['total']];
    }
}
