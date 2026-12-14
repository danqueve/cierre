<?php

declare(strict_types=1);

namespace Tests\Db;

use PDO;

/**
 * DSN de las pruebas de base. Por defecto, la base del .env. Para correrlas contra una copia descartable
 * (por ejemplo, otro motor) se pueden pasar CIERRES_TEST_DB (nombre de la base) y CIERRES_TEST_PORT (puerto).
 *
 * @param array<string, string> $env lo leído del .env
 */
function dsn_de_pruebas(array $env): string
{
    $puerto = (int)getenv('CIERRES_TEST_PORT');
    return 'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ($puerto > 0 ? ';port=' . $puerto : '')
        . ';dbname=' . (getenv('CIERRES_TEST_DB') ?: ($env['DB_NAME'] ?? 'c2881399_cierres')) . ';charset=utf8mb4';
}

/**
 * Por qué NO se puede escribir en esta base desde una prueba (null si se puede). Sin InnoDB no hay transacciones:
 * el rollback no desharía nada y las pruebas dejarían filas en la base. Toda prueba que escriba tiene que preguntarlo.
 */
function motivo_para_no_escribir(PDO $pdo): ?string
{
    $sinTransacciones = $pdo->query(
        "SELECT table_name FROM information_schema.tables
          WHERE table_schema = DATABASE() AND engine <> 'InnoDB'
            AND table_name IN ('cierres_semanales', 'detalles_diarios', 'usuarios', 'auditoria', 'login_intentos',
                               'zonas', 'empleados', 'semanas_estado', 'rendiciones',
                               'asis_marcas', 'asis_dispositivos', 'asis_config')"
    )->fetchAll(PDO::FETCH_COLUMN);

    return $sinTransacciones
        ? 'Hay tablas sin transacciones (' . implode(', ', $sinTransacciones) . '): las pruebas dejarían filas en la base. Ver db/verificaciones/migraciones.sql y db/reparaciones/.'
        : null;
}

/**
 * Conexión y datos de prueba para los tests que usan la base local (.env).
 *
 * Cada test trabaja dentro de una transacción que SIEMPRE se revierte en tearDown: no queda nada en la base.
 * Los datos de prueba usan una semana de 2099 y zonas/empleados creados dentro de la transacción, así nunca se
 * mezclan con los cierres reales. Si la base no tiene el esquema que el test necesita, el test se saltea.
 *
 * Para correrlas contra una copia descartable en vez de la base del .env: CIERRES_TEST_DB=nombre_de_la_copia
 * (y CIERRES_TEST_PORT=3307 si está en otro servidor).
 */
trait ConexionDb
{
    private static PDO $pdo;
    private static int $usuarioId;
    /** @var array<string, mixed> */
    private array $sesionAnterior = [];

    protected static function conectarOSaltar(int $esquemaMinimo): void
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
                dsn_de_pruebas($env),
                $env['DB_USER'] ?? 'root',
                $env['DB_PASS'] ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        } catch (\PDOException $e) {
            self::markTestSkipped('No hay conexión local a la base para las pruebas de escritura transaccional.');
        }

        // Mismo modo que includes/db.php: un valor fuera de rango o un dato truncado falla en vez de corregirse en silencio
        self::$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

        if ($motivo = motivo_para_no_escribir(self::$pdo)) {
            self::markTestSkipped($motivo);
        }

        $version = (int)self::$pdo->query('SELECT MAX(version) FROM schema_migraciones')->fetchColumn();
        if ($version < $esquemaMinimo) {
            self::markTestSkipped('Este test requiere el esquema ' . str_pad((string)$esquemaMinimo, 3, '0', STR_PAD_LEFT) . ' (la base tiene el ' . $version . ').');
        }
        $usuario = self::$pdo->query("SELECT id FROM usuarios WHERE rol = 'admin' ORDER BY id LIMIT 1")->fetch();
        if (!$usuario) {
            self::markTestSkipped('Se requiere al menos un usuario administrador en la base local.');
        }
        self::$usuarioId = (int)$usuario['id'];
    }

    protected function setUp(): void
    {
        $this->sesionAnterior = $_SESSION ?? [];
        self::$pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (self::$pdo->inTransaction()) {
            self::$pdo->rollBack();
        }
        $_SESSION = $this->sesionAnterior;
    }

    protected function iniciarSesion(string $rol): void
    {
        $_SESSION['user_id'] = self::$usuarioId;
        $_SESSION['username'] = 'phpunit';
        $_SESSION['role'] = $rol;
    }

    /** Lunes de una semana de 2099 (nunca coincide con datos reales). */
    protected function lunesDePrueba(): string
    {
        return semana_lunes('2099-12-15');
    }

    protected function crearZona(): array
    {
        $nombre = '__phpunit_' . bin2hex(random_bytes(5));
        self::$pdo->prepare('INSERT INTO zonas (nombre, porcentaje_comision, activo) VALUES (?, 6, 1)')->execute([$nombre]);
        return ['id' => (int)self::$pdo->lastInsertId(), 'nombre' => $nombre];
    }

    /**
     * Cobranza con efectivo 100.000 y transferencia 50.000 el lunes, comisión 6 %:
     * bruto 150.000, comisión 9.000, efectivo esperado 91.000 y transferencias esperadas 50.000.
     */
    protected function crearCobranza(?array $zona = null): int
    {
        $zona = $zona ?? $this->crearZona();
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales
                (tipo, zona, zona_id, fecha_inicio, saldo_favor, descuento_creditos, valor_hora, porcentaje_comision, vigente, version)
             VALUES ('cobranza', ?, ?, ?, 0, 0, 0, 6, 1, 0)"
        )->execute([$zona['nombre'], $zona['id'], $this->lunesDePrueba()]);
        $id = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare(
            "INSERT INTO detalles_diarios (cierre_id, dia_semana, efectivo, transferencia, gasto_monto)
             VALUES (?, 'LUNES', 100000, 50000, 0)"
        )->execute([$id]);
        return $id;
    }

    /** Empleado activo creado dentro de la transacción (nunca se mezcla con los reales). */
    protected function crearEmpleado(?string $pinHash = null): array
    {
        $nombre = '__phpunit_' . bin2hex(random_bytes(5));
        self::$pdo->prepare('INSERT INTO empleados (nombre, valor_hora, activo) VALUES (?, 1000, 1)')->execute([$nombre]);
        $id = (int)self::$pdo->lastInsertId();
        if ($pinHash !== null) {
            self::$pdo->prepare('UPDATE empleados SET pin_hash = ? WHERE id = ?')->execute([$pinHash, $id]);
        }
        return ['id' => $id, 'nombre' => $nombre];
    }

    protected function versionDelCierre(int $cierreId): int
    {
        $st = self::$pdo->prepare('SELECT version FROM cierres_semanales WHERE id = ?');
        $st->execute([$cierreId]);
        return (int)$st->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    protected function rendicionDe(int $cierreId): ?array
    {
        $st = self::$pdo->prepare('SELECT * FROM rendiciones WHERE cierre_id = ?');
        $st->execute([$cierreId]);
        return $st->fetch() ?: null;
    }
}
