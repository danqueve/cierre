<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * Renombrar una zona o un empleado en Catálogos (esquema 004), dentro de una transacción que se revierte.
 */
final class CatalogosDbTest extends TestCase
{
    use ConexionDb;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(4);
    }

    public function test_renombrar_una_zona_actualiza_sus_cierres_sin_tocar_importes_ni_versiones(): void
    {
        $zona = $this->crearZona();
        $cierreId = $this->crearCobranza($zona);
        $versionAntes = $this->versionDelCierre($cierreId);

        $nuevo = $zona['nombre'] . '_renombrada';
        $this->assertSame(1, propagar_nombre_catalogo(self::$pdo, 'zona', $zona['id'], $nuevo));

        $cierre = self::$pdo->prepare('SELECT zona, version FROM cierres_semanales WHERE id = ?');
        $cierre->execute([$cierreId]);
        $fila = $cierre->fetch();
        $this->assertSame($nuevo, $fila['zona'], 'el historial y los reportes agrupan por este texto');
        $this->assertSame($versionAntes, (int)$fila['version'], 'renombrar no cuenta como editar la liquidación');

        $importes = self::$pdo->prepare('SELECT efectivo, transferencia FROM detalles_diarios WHERE cierre_id = ?');
        $importes->execute([$cierreId]);
        $this->assertSame(['efectivo' => '100000.00', 'transferencia' => '50000.00'], $importes->fetch());
    }

    public function test_renombrar_un_empleado_actualiza_sus_jornales(): void
    {
        $nombre = '__phpunit_' . bin2hex(random_bytes(5));
        self::$pdo->prepare('INSERT INTO empleados (nombre, valor_hora, es_administrativo, activo) VALUES (?, 3500, 0, 1)')->execute([$nombre]);
        $empleadoId = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare(
            "INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, descuento_creditos, creado_por)
             VALUES ('jornal', ?, ?, ?, 3500, 0, 0, ?)"
        )->execute([$nombre, $empleadoId, $this->lunesDePrueba(), self::$usuarioId]);

        $this->assertSame(1, propagar_nombre_catalogo(self::$pdo, 'empleado', $empleadoId, $nombre . '_nuevo'));
        $texto = self::$pdo->prepare('SELECT zona FROM cierres_semanales WHERE empleado_id = ?');
        $texto->execute([$empleadoId]);
        $this->assertSame($nombre . '_nuevo', $texto->fetchColumn());
    }

    public function test_renombrar_una_zona_no_reabre_las_rendiciones_ya_conciliadas(): void
    {
        $version = (int)self::$pdo->query('SELECT MAX(version) FROM schema_migraciones')->fetchColumn();
        if ($version < ESQUEMA_RENDICIONES) {
            $this->markTestSkipped('Requiere el esquema 007 (rendiciones).');
        }
        $this->iniciarSesion('admin');
        $zona = $this->crearZona();
        $cierreId = $this->crearCobranza($zona);
        guardar_rendicion(self::$pdo, $cierreId, $this->versionDelCierre($cierreId), 0, 91000.00, 50000.00, '', true);
        $this->assertSame('conciliada', $this->rendicionDe($cierreId)['estado']);

        propagar_nombre_catalogo(self::$pdo, 'zona', $zona['id'], $zona['nombre'] . '_renombrada');

        $this->assertSame('conciliada', $this->rendicionDe($cierreId)['estado'], 'cambiar solo el texto del nombre no invalida lo rendido');
    }
}
