<?php
/**
 * Catálogos de zonas (cobranzas) y de empleados (jornales), migración 003.
 * Reemplazan las listas que estaban escritas en el código. Antes de la migración se usan las listas de siempre.
 */

/** Zonas de siempre: solo se usan si la base todavía no tiene la migración 003. */
const ZONAS_FIJAS = ['Zona Este', 'Zona Norte', 'Zona Sur', 'Zona Sgo', 'Leales', 'Catamarca', 'Tafi del Valle', 'Sureste'];
const EMPLEADOS_FIJOS = ['Alejandro', 'Lourdes', 'Maxi', 'Cristian', 'Nahuel', 'Carla'];

/**
 * Zonas activas, en orden, para cargar cobranzas.
 * @return array<int, array{id: ?int, nombre: string, porcentaje_comision: float}>
 */
function zonas_activas(PDO $pdo): array
{
    if (esquema_version($pdo) >= 3) {
        $filas = $pdo->query('SELECT id, nombre, porcentaje_comision FROM zonas WHERE activo = 1 ORDER BY orden, nombre')->fetchAll();
        return array_map(static function ($z) {
            return ['id' => (int)$z['id'], 'nombre' => $z['nombre'], 'porcentaje_comision' => (float)$z['porcentaje_comision']];
        }, $filas);
    }
    return array_map(static function ($n) {
        return ['id' => null, 'nombre' => $n, 'porcentaje_comision' => COMISION_DEFAULT];
    }, ZONAS_FIJAS);
}

/**
 * Empleados activos, en orden, para cargar jornales.
 * @return array<int, array{id: ?int, nombre: string, valor_hora: ?float, es_administrativo: bool}>
 */
function empleados_activos(PDO $pdo): array
{
    if (esquema_version($pdo) >= 3) {
        $filas = $pdo->query('SELECT id, nombre, valor_hora, es_administrativo FROM empleados WHERE activo = 1 ORDER BY orden, nombre')->fetchAll();
        return array_map(static function ($e) {
            return [
                'id' => (int)$e['id'], 'nombre' => $e['nombre'],
                'valor_hora' => $e['valor_hora'] !== null ? (float)$e['valor_hora'] : null,
                'es_administrativo' => !empty($e['es_administrativo']),
            ];
        }, $filas);
    }
    return array_map(static function ($n) {
        return ['id' => null, 'nombre' => $n, 'valor_hora' => null, 'es_administrativo' => in_array($n, ['Alejandro', 'Lourdes', 'Maxi'], true)];
    }, EMPLEADOS_FIJOS);
}

/** Busca una zona ACTIVA por nombre (sin distinguir mayúsculas). null si no existe o está inactiva. */
function buscar_zona(PDO $pdo, string $nombre): ?array
{
    $nombre = trim($nombre);
    foreach (zonas_activas($pdo) as $z) {
        if (strcasecmp($z['nombre'], $nombre) === 0) {
            return $z;
        }
    }
    return null;
}

/** Busca un empleado ACTIVO por nombre. null si no existe o está inactivo. */
function buscar_empleado(PDO $pdo, string $nombre): ?array
{
    $nombre = trim($nombre);
    foreach (empleados_activos($pdo) as $e) {
        if (strcasecmp($e['nombre'], $nombre) === 0) {
            return $e;
        }
    }
    return null;
}

/**
 * Nombres de zona para filtrar reportes: las activas y las inactivas que tienen cierres (por ejemplo, un nombre histórico).
 * @return string[]
 */
function zonas_para_reporte(PDO $pdo): array
{
    if (esquema_version($pdo) >= 4) {
        return $pdo->query(
            'SELECT z.nombre FROM zonas z
              WHERE z.activo = 1 OR EXISTS (SELECT 1 FROM cierres_semanales c WHERE c.zona_id = z.id)
              ORDER BY z.orden, z.nombre'
        )->fetchAll(PDO::FETCH_COLUMN);
    }
    return array_merge(ZONAS_FIJAS, ['Zona 4a6']);
}

/**
 * Al renombrar una zona o un empleado, el nombre guardado en sus cierres (columna zona) se actualiza también: así el
 * historial y los reportes, que agrupan por ese texto, no quedan partidos entre el nombre viejo y el nuevo.
 * Cambia solo el texto: no toca importes ni la versión del cierre, y no reabre rendiciones ya conciliadas.
 * Debe llamarse dentro de la misma transacción que renombra el catálogo.
 *
 * @param string $tipo 'zona' o 'empleado'
 * @return int cantidad de cierres actualizados
 */
function propagar_nombre_catalogo(PDO $pdo, string $tipo, int $id, string $nombre): int
{
    if (esquema_version($pdo) < 4) {
        return 0;   // antes de la migración 004 los cierres no están vinculados a zona_id / empleado_id
    }
    $columna = $tipo === 'empleado' ? 'empleado_id' : 'zona_id';
    $st = $pdo->prepare('UPDATE cierres_semanales SET zona = ? WHERE ' . $columna . ' = ?');
    $st->execute([$nombre, $id]);
    return $st->rowCount();
}
