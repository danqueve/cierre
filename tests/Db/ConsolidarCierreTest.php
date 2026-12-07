<?php

declare(strict_types=1);

namespace Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

final class ConsolidarCierreTest extends TestCase
{
    private static PDO $pdo;
    private static int $usuarioId;
    private static int $zonaId;
    private static string $zonaNombre;

    public static function setUpBeforeClass(): void
    {
        $rutaEnv = __DIR__ . '/../../.env';
        if (!is_file($rutaEnv)) {
            self::markTestSkipped('Falta el archivo local .env para las pruebas de base de datos.');
        }

        $env = [];
        foreach (file($rutaEnv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
            if (strpos(trim($linea), '#') === 0 || strpos($linea, '=') === false) {
                continue;
            }
            [$clave, $valor] = explode('=', $linea, 2);
            $env[trim($clave)] = trim($valor);
        }

        try {
            self::$pdo = new PDO(
                'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ';dbname=' . ($env['DB_NAME'] ?? 'c2881399_cierres') . ';charset=utf8mb4',
                $env['DB_USER'] ?? 'root',
                $env['DB_PASS'] ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        } catch (\PDOException $e) {
            self::markTestSkipped('No hay conexión local a MySQL para las pruebas de escritura transaccional.');
        }

        if ($motivo = motivo_para_no_escribir(self::$pdo)) {
            self::markTestSkipped($motivo);
        }
        $version = (int)self::$pdo->query('SELECT MAX(version) FROM schema_migraciones')->fetchColumn();
        if ($version < 4) {
            self::markTestSkipped('Las pruebas de anulación requieren el esquema 004.');
        }
        $usuario = self::$pdo->query("SELECT id FROM usuarios WHERE rol = 'admin' ORDER BY id LIMIT 1")->fetch();
        $zona = self::$pdo->query('SELECT id, nombre FROM zonas ORDER BY id LIMIT 1')->fetch();
        if (!$usuario || !$zona) {
            self::markTestSkipped('Se requiere al menos un admin y una zona para probar anulación/restauración.');
        }
        self::$usuarioId = (int)$usuario['id'];
        self::$zonaId = (int)$zona['id'];
        self::$zonaNombre = (string)$zona['nombre'];
    }

    public function test_anular_y_restaurar_conserva_el_cierre_y_audita_ambos_cambios(): void
    {
        $sesionAnterior = $_SESSION ?? [];
        $_SESSION['user_id'] = self::$usuarioId;
        $_SESSION['username'] = 'phpunit';
        $fecha = date('Y-m-d', strtotime('monday next week', strtotime('2099-12-01')));
        $zonaPrueba = '__phpunit_' . bin2hex(random_bytes(6));

        self::$pdo->beginTransaction();
        try {
            self::$pdo->prepare(
                "INSERT INTO cierres_semanales
                    (tipo, zona, zona_id, fecha_inicio, saldo_favor, descuento_creditos, valor_hora, porcentaje_comision, vigente, version)
                 VALUES ('cobranza', ?, ?, ?, 0, 0, 0, 6, 1, 0)"
            )->execute([$zonaPrueba, self::$zonaId, $fecha]);
            $cierreId = (int)self::$pdo->lastInsertId();

            anular_cierre(self::$pdo, $cierreId, 0, 'Anulación de prueba unitaria');
            $anulado = self::$pdo->prepare('SELECT vigente, version FROM cierres_semanales WHERE id = ?');
            $anulado->execute([$cierreId]);
            $estadoAnulado = $anulado->fetch();
            $this->assertNull($estadoAnulado['vigente']);
            $this->assertSame(1, (int)$estadoAnulado['version']);

            self::$pdo->prepare('UPDATE cierres_semanales SET fecha_inicio = ? WHERE id = ?')
                ->execute([sumar_dias($fecha, 2), $cierreId]);
            restaurar_cierre(self::$pdo, $cierreId, 1, 'Restauración de prueba unitaria');
            $restaurado = self::$pdo->prepare('SELECT vigente, version, fecha_inicio FROM cierres_semanales WHERE id = ?');
            $restaurado->execute([$cierreId]);
            $estadoRestaurado = $restaurado->fetch();
            $this->assertSame(1, (int)$estadoRestaurado['vigente']);
            $this->assertSame(2, (int)$estadoRestaurado['version']);
            $this->assertSame($fecha, $estadoRestaurado['fecha_inicio']);

            $auditoria = self::$pdo->prepare(
                "SELECT accion FROM auditoria WHERE entidad = 'cierre' AND entidad_id = ? ORDER BY id"
            );
            $auditoria->execute([$cierreId]);
            $this->assertSame(['anular_cierre', 'restaurar_cierre'], $auditoria->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            if (self::$pdo->inTransaction()) {
                self::$pdo->rollBack();
            }
            $_SESSION = $sesionAnterior;
        }
    }
}
