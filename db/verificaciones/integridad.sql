-- Controles de integridad de la base. Solo lee: no modifica nada.
--
-- Cuándo correrlo:
--   · después de restaurar un respaldo en una base NUEVA (prueba de restauración), y
--   · antes y después de subir migraciones a producción.
--
-- Cómo leerlo: la columna `problemas` tiene que dar 0 en todas las filas de "CONTROL".
-- Si alguna da más de 0, ese dato ya estaba mal en la base de origen: el respaldo no lo causó.
-- Requiere el esquema 008 (SELECT MAX(version) FROM schema_migraciones).

-- ─── CONTROL: cada fila debe dar 0 ───────────────────────────────────────────
SELECT 'Cierres vigentes cuyo inicio no es lunes' AS control, COUNT(*) AS problemas
  FROM cierres_semanales WHERE vigente = 1 AND WEEKDAY(fecha_inicio) <> 0
UNION ALL
SELECT 'Semanas duplicadas (mismo tipo, zona/empleado y lunes, vigentes)', COUNT(*) FROM (
    SELECT 1 FROM cierres_semanales WHERE vigente = 1
     GROUP BY tipo, IFNULL(zona_id, 0), IFNULL(empleado_id, 0), fecha_inicio HAVING COUNT(*) > 1) d
UNION ALL
SELECT 'Días repetidos dentro de un mismo cierre', COUNT(*) FROM (
    SELECT 1 FROM detalles_diarios GROUP BY cierre_id, dia_semana HAVING COUNT(*) > 1) d
UNION ALL
SELECT 'Días cargados sin su cierre (huérfanos)', COUNT(*)
  FROM detalles_diarios d LEFT JOIN cierres_semanales c ON c.id = d.cierre_id WHERE c.id IS NULL
UNION ALL
SELECT 'Importes negativos en los días', COUNT(*)
  FROM detalles_diarios WHERE efectivo < 0 OR transferencia < 0 OR gasto_monto < 0
UNION ALL
SELECT 'Importes negativos en las cabeceras (saldo o descuento)', COUNT(*)
  FROM cierres_semanales WHERE saldo_favor < 0 OR descuento_creditos < 0
UNION ALL
SELECT 'Cierres anulados sin fecha de anulación', COUNT(*)
  FROM cierres_semanales WHERE vigente IS NULL AND anulado_en IS NULL
UNION ALL
SELECT 'Rendiciones sin su cierre', COUNT(*)
  FROM rendiciones r LEFT JOIN cierres_semanales c ON c.id = r.cierre_id WHERE c.id IS NULL
UNION ALL
SELECT 'Semanas cerradas sin quién las cerró', COUNT(*)
  FROM semanas_estado WHERE estado = 'cerrada' AND cerrada_por IS NULL
UNION ALL
SELECT 'Usuarios repetidos', COUNT(*) FROM (SELECT 1 FROM usuarios GROUP BY username HAVING COUNT(*) > 1) u
UNION ALL
SELECT 'Usuarios con un rol que no existe', COUNT(*)
  FROM usuarios WHERE rol NOT IN ('admin', 'supervisor', 'consulta')
UNION ALL
SELECT 'Marcas de asistencia sin su empleado', COUNT(*)
  FROM asis_marcas m LEFT JOIN empleados e ON e.id = m.empleado_id WHERE e.id IS NULL
UNION ALL
SELECT 'Marcas de asistencia vigentes en domingo (no se ficha ni se liquida)', COUNT(*)
  FROM asis_marcas WHERE anulada = 0 AND WEEKDAY(momento) = 6
UNION ALL
SELECT 'Liquidaciones por fichaje que no son jornales o no dicen cuándo se liquidaron', COUNT(*)
  FROM cierres_semanales WHERE origen = 'fichaje' AND (tipo <> 'jornal' OR liquidado_en IS NULL)
UNION ALL
SELECT 'Liquidaciones por fichaje con un día sin entrada o sin salida', COUNT(*)
  FROM cierres_semanales c JOIN detalles_diarios d ON d.cierre_id = c.id
 WHERE c.origen = 'fichaje' AND c.vigente = 1 AND (d.hora_entrada IS NULL OR d.hora_salida IS NULL)
UNION ALL
SELECT 'Empleados con el mismo PIN', COUNT(*)
  FROM (SELECT 1 FROM empleados WHERE pin_hash IS NOT NULL GROUP BY pin_hash HAVING COUNT(*) > 1) p;

-- ─── PARA REVISAR: no son errores, sirven para comparar con la base de origen ─
SELECT 'Última migración aplicada' AS dato, MAX(version) AS valor FROM schema_migraciones
UNION ALL SELECT 'Cobranzas vigentes', COUNT(*) FROM cierres_semanales WHERE vigente = 1 AND tipo = 'cobranza'
UNION ALL SELECT 'Jornales vigentes',  COUNT(*) FROM cierres_semanales WHERE vigente = 1 AND tipo = 'jornal'
UNION ALL SELECT 'Cierres anulados',   COUNT(*) FROM cierres_semanales WHERE vigente IS NULL
UNION ALL SELECT 'Días cargados',      COUNT(*) FROM detalles_diarios
UNION ALL SELECT 'Rendiciones',        COUNT(*) FROM rendiciones
UNION ALL SELECT 'Registros de auditoría', COUNT(*) FROM auditoria
UNION ALL SELECT 'Marcas de asistencia vigentes', COUNT(*) FROM asis_marcas WHERE anulada = 0
UNION ALL SELECT 'Tablets de asistencia activas', COUNT(*) FROM asis_dispositivos WHERE activo = 1
UNION ALL SELECT 'Usuarios',           COUNT(*) FROM usuarios
UNION ALL SELECT 'Usuarios con contraseña en formato antiguo (no pueden ingresar hasta que se les resetee)', COUNT(*) FROM usuarios WHERE password NOT LIKE '$%'
UNION ALL SELECT 'Total cobrado (efectivo + transferencias) de cobranzas vigentes', ROUND(SUM(d.efectivo + d.transferencia), 2)
  FROM detalles_diarios d JOIN cierres_semanales c ON c.id = d.cierre_id WHERE c.vigente = 1 AND c.tipo = 'cobranza';
