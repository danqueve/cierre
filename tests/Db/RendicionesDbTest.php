<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Rendiciones sobre la base real (esquema 007), siempre dentro de una transacción que se revierte.
 * Cubren lo que antes solo se probaba a mano: guardar sin sintaxis exclusiva de un motor, separación de funciones
 * y detección de una conciliación vencida sin depender de triggers.
 */
final class RendicionesDbTest extends TestCase
{
    use ConexionDb;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(ESQUEMA_RENDICIONES);
    }

    public function test_guarda_y_actualiza_la_rendicion_con_insert_y_update_explicitos(): void
    {
        $this->iniciarSesion('supervisor');
        $cierreId = $this->crearCobranza();
        $versionCierre = $this->versionDelCierre($cierreId);

        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, 'primera carga', false);
        $fila = $this->rendicionDe($cierreId);
        $this->assertNotNull($fila);
        $this->assertSame('pendiente', $fila['estado']);
        $this->assertSame('91000.00', $fila['esperado_efectivo'], 'efectivo - comisión: 100.000 - 9.000');
        $this->assertSame('50000.00', $fila['esperado_transferencias']);
        $this->assertSame(0, (int)$fila['version']);
        $this->assertSame($versionCierre, (int)$fila['version_cierre']);

        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 90000.00, 50000.00, 'corregida', false);
        $fila = $this->rendicionDe($cierreId);
        $this->assertSame('con_diferencia', $fila['estado']);
        $this->assertSame('-1000.00', $fila['diferencia'], 'faltante de 1.000');
        $this->assertSame(1, (int)$fila['version']);

        $cantidad = self::$pdo->prepare('SELECT COUNT(*) FROM rendiciones WHERE cierre_id = ?');
        $cantidad->execute([$cierreId]);
        $this->assertSame(1, (int)$cantidad->fetchColumn(), 'guardar dos veces no duplica la fila');

        $auditoria = self::$pdo->prepare("SELECT accion FROM auditoria WHERE entidad = 'rendicion' AND entidad_id = ? ORDER BY id");
        $auditoria->execute([$cierreId]);
        $this->assertSame(['guardar_rendicion', 'guardar_rendicion'], $auditoria->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_una_version_vieja_de_la_rendicion_se_rechaza(): void
    {
        $this->iniciarSesion('supervisor');
        $cierreId = $this->crearCobranza();
        $versionCierre = $this->versionDelCierre($cierreId);
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, '', false);   // alta: versión 0
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 90000.00, 50000.00, '', false);   // cambio: pasa a la versión 1

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('modificada en otra sesión');
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 1.00, 1.00, '', false);   // otra pestaña con la versión 0 vieja
    }

    public function test_solo_un_administrador_concilia_y_modifica_una_conciliacion_vigente(): void
    {
        $this->iniciarSesion('supervisor');
        $cierreId = $this->crearCobranza();
        $versionCierre = $this->versionDelCierre($cierreId);
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, '', false);

        try {
            guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, '', true);
            $this->fail('El supervisor no debería poder conciliar.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Solo un administrador puede conciliar', $e->getMessage());
        }

        $this->iniciarSesion('admin');
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, '', true);
        $fila = $this->rendicionDe($cierreId);
        $this->assertSame('conciliada', $fila['estado']);
        $this->assertSame(self::$usuarioId, (int)$fila['conciliada_por']);

        $this->iniciarSesion('supervisor');
        try {
            guardar_rendicion(self::$pdo, $cierreId, $versionCierre, (int)$fila['version'], 91000.00, 50000.00, 'la toco yo', false);
            $this->fail('El supervisor no debería poder modificar una rendición conciliada y vigente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ya fue conciliada', $e->getMessage());
        }
        $this->assertSame('conciliada', $this->rendicionDe($cierreId)['estado'], 'la conciliación queda como estaba');
    }

    public function test_conciliar_una_diferencia_exige_motivo(): void
    {
        $this->iniciarSesion('admin');
        $cierreId = $this->crearCobranza();
        $versionCierre = $this->versionDelCierre($cierreId);

        $this->expectException(\InvalidArgumentException::class);
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 90000.00, 50000.00, '', true, '');
    }

    public function test_una_conciliacion_vencida_se_marca_pendiente_y_el_supervisor_puede_volver_a_cargarla(): void
    {
        $this->iniciarSesion('admin');
        $cierreId = $this->crearCobranza();
        $versionCierre = $this->versionDelCierre($cierreId);
        guardar_rendicion(self::$pdo, $cierreId, $versionCierre, 0, 91000.00, 50000.00, '', true);
        $this->assertNotContains($cierreId, $this->idsPendientesDelChecklist(), 'conciliada y vigente: no está pendiente');

        // Se edita la liquidación (como hace cargar.php: sube la versión del cierre)
        self::$pdo->prepare('UPDATE cierres_semanales SET version = version + 1 WHERE id = ?')->execute([$cierreId]);
        // Sin triggers la rendición seguiría figurando como "conciliada" con la versión vieja. Si hay triggers ya se
        // habría reseteado: se fuerza ese estado para probar el camino que NO depende de ellos.
        self::$pdo->prepare(
            "UPDATE rendiciones SET estado = 'conciliada', conciliada_por = ?, conciliada_en = NOW(), version_cierre = ? WHERE cierre_id = ?"
        )->execute([self::$usuarioId, $versionCierre, $cierreId]);

        $this->assertContains($cierreId, $this->idsPendientesDelChecklist(), 'la versión del cierre cambió: hay que revisarla de nuevo');

        $this->iniciarSesion('supervisor');
        $versionRendicion = (int)$this->rendicionDe($cierreId)['version'];
        guardar_rendicion(self::$pdo, $cierreId, $this->versionDelCierre($cierreId), $versionRendicion, 91000.00, 50000.00, 'revisada', false);
        $this->assertSame('pendiente', $this->rendicionDe($cierreId)['estado']);
        $this->assertSame($this->versionDelCierre($cierreId), (int)$this->rendicionDe($cierreId)['version_cierre']);
    }

    /** @return int[] */
    private function idsPendientesDelChecklist(): array
    {
        $checklist = checklist_cierre_semana(self::$pdo, $this->lunesDePrueba());
        return array_map('intval', array_column($checklist['rendiciones_pendientes'] ?? [], 'id'));
    }
}
