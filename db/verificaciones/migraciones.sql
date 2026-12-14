-- ¿Falta migrar algo? Solo lee: no modifica nada.
--
-- Revisa objeto por objeto lo que crea cada migración (tablas y su motor, columnas, índices y restricciones),
-- no solo lo anotado en schema_migraciones: una migración puede figurar y estar incompleta, o haberse salteado.
--
-- Uso:  mysql -t NOMBRE_DE_LA_BASE < db/verificaciones/migraciones.sql   (o pegarlo en phpMyAdmin)
-- Todas las filas tienen que decir COMPLETA. Requiere la tabla schema_migraciones (migración 000).
--   SIN APLICAR: correr ese archivo.   INCOMPLETA o A MEDIAS: NO volver a correrlo entero (daría error); falta solo lo
--   que dice la columna "falta" (para las tablas de 006 y 007 está db/reparaciones/tablas_006_007.sql).

SELECT e.mig AS migracion,
       IF(MAX(m.version) IS NULL, 'no', 'sí') AS registrada,
       CASE
         WHEN SUM(e.ok = 0) = 0 AND MAX(m.version) IS NOT NULL THEN 'COMPLETA'
         WHEN SUM(e.ok = 0) = 0 THEN 'APLICADA SIN REGISTRAR'
         WHEN MAX(m.version) IS NULL AND SUM(e.ok = 1) = 0 THEN 'SIN APLICAR'
         WHEN MAX(m.version) IS NULL THEN 'A MEDIAS'
         ELSE 'INCOMPLETA'
       END AS estado,
       IFNULL(GROUP_CONCAT(IF(e.ok = 0, e.objeto, NULL) ORDER BY e.objeto SEPARATOR ', '), '') AS falta
  FROM (
    SELECT o.mig, o.objeto,
           CASE o.clase
             WHEN 'tabla'       THEN EXISTS (SELECT 1 FROM information_schema.tables t
                                              WHERE t.table_schema = DATABASE() AND t.table_name = o.tabla AND t.engine = 'InnoDB')
             WHEN 'columna'     THEN EXISTS (SELECT 1 FROM information_schema.columns c
                                              WHERE c.table_schema = DATABASE() AND c.table_name = o.tabla AND c.column_name = o.nombre)
             WHEN 'obligatoria' THEN EXISTS (SELECT 1 FROM information_schema.columns c
                                              WHERE c.table_schema = DATABASE() AND c.table_name = o.tabla AND c.column_name = o.nombre AND c.is_nullable = 'NO')
             WHEN 'indice'      THEN EXISTS (SELECT 1 FROM information_schema.statistics s
                                              WHERE s.table_schema = DATABASE() AND s.table_name = o.tabla AND s.index_name = o.nombre)
             WHEN 'sin_indice'  THEN NOT EXISTS (SELECT 1 FROM information_schema.statistics s
                                              WHERE s.table_schema = DATABASE() AND s.table_name = o.tabla AND s.index_name = o.nombre)
             WHEN 'restriccion' THEN EXISTS (SELECT 1 FROM information_schema.table_constraints k
                                              WHERE k.constraint_schema = DATABASE() AND k.table_name = o.tabla AND k.constraint_name = o.nombre)
           END AS ok
      FROM (
        SELECT '000' AS mig, 'tabla' AS clase, 'schema_migraciones' AS tabla, '' AS nombre, 'tabla schema_migraciones (InnoDB)' AS objeto
        UNION ALL SELECT '001', 'tabla', 'login_intentos', '', 'tabla login_intentos (InnoDB)'
        UNION ALL SELECT '001', 'columna', 'usuarios', 'debe_cambiar_password', 'columna usuarios.debe_cambiar_password'
        UNION ALL SELECT '001', 'columna', 'usuarios', 'ultimo_login', 'columna usuarios.ultimo_login'
        UNION ALL SELECT '001', 'indice', 'usuarios', 'uq_usuarios_username', 'clave única usuarios.uq_usuarios_username'
        UNION ALL SELECT '002', 'tabla', 'auditoria', '', 'tabla auditoria (InnoDB)'
        UNION ALL SELECT '003', 'tabla', 'zonas', '', 'tabla zonas (InnoDB)'
        UNION ALL SELECT '003', 'tabla', 'empleados', '', 'tabla empleados (InnoDB)'
        UNION ALL SELECT '003', 'indice', 'zonas', 'uq_zonas_nombre', 'clave única zonas.uq_zonas_nombre'
        UNION ALL SELECT '003', 'indice', 'empleados', 'uq_empleados_nombre', 'clave única empleados.uq_empleados_nombre'
        UNION ALL SELECT '004', 'columna', 'cierres_semanales', 'tipo', 'columna tipo'
        UNION ALL SELECT '004', 'columna', 'cierres_semanales', 'zona_id', 'columna zona_id'
        UNION ALL SELECT '004', 'columna', 'cierres_semanales', 'empleado_id', 'columna empleado_id'
        UNION ALL SELECT '004', 'columna', 'cierres_semanales', 'vigente', 'columna vigente'
        UNION ALL SELECT '004', 'columna', 'cierres_semanales', 'version', 'columna version'
        UNION ALL SELECT '004', 'columna', 'detalles_diarios', 'cruza_medianoche', 'columna detalles_diarios.cruza_medianoche'
        UNION ALL SELECT '004', 'obligatoria', 'cierres_semanales', 'saldo_favor', 'saldo_favor NOT NULL'
        UNION ALL SELECT '004', 'obligatoria', 'cierres_semanales', 'valor_hora', 'valor_hora NOT NULL'
        UNION ALL SELECT '004', 'obligatoria', 'detalles_diarios', 'efectivo', 'detalles_diarios.efectivo NOT NULL'
        UNION ALL SELECT '004', 'indice', 'cierres_semanales', 'ix_cierres_tipo_fecha', 'índice ix_cierres_tipo_fecha'
        UNION ALL SELECT '004', 'restriccion', 'cierres_semanales', 'fk_cierre_zona', 'clave foránea fk_cierre_zona'
        UNION ALL SELECT '004', 'restriccion', 'cierres_semanales', 'fk_cierre_empleado', 'clave foránea fk_cierre_empleado'
        UNION ALL SELECT '005', 'sin_indice', 'cierres_semanales', 'unique_cierre', 'quitar la clave vieja unique_cierre (impide recargar un cierre anulado)'
        UNION ALL SELECT '005', 'indice', 'cierres_semanales', 'uq_cierre_zona_semana_vigente', 'clave uq_cierre_zona_semana_vigente'
        UNION ALL SELECT '005', 'indice', 'cierres_semanales', 'uq_cierre_empleado_semana_vigente', 'clave uq_cierre_empleado_semana_vigente'
        UNION ALL SELECT '005', 'indice', 'detalles_diarios', 'uq_detalle_cierre_dia', 'clave uq_detalle_cierre_dia'
        UNION ALL SELECT '005', 'restriccion', 'cierres_semanales', 'ck_cierre_fecha_lunes', 'regla ck_cierre_fecha_lunes'
        UNION ALL SELECT '005', 'restriccion', 'cierres_semanales', 'ck_cierre_importes_no_negativos', 'regla ck_cierre_importes_no_negativos'
        UNION ALL SELECT '005', 'restriccion', 'cierres_semanales', 'ck_cierre_comision_rango', 'regla ck_cierre_comision_rango'
        UNION ALL SELECT '005', 'restriccion', 'cierres_semanales', 'ck_cierre_vigencia', 'regla ck_cierre_vigencia'
        UNION ALL SELECT '005', 'restriccion', 'cierres_semanales', 'ck_cierre_tipo_coherente', 'regla ck_cierre_tipo_coherente'
        UNION ALL SELECT '005', 'restriccion', 'detalles_diarios', 'ck_detalle_importes_no_negativos', 'regla ck_detalle_importes_no_negativos'
        UNION ALL SELECT '006', 'tabla', 'semanas_estado', '', 'tabla semanas_estado en InnoDB'
        UNION ALL SELECT '006', 'restriccion', 'semanas_estado', 'ck_semana_estado_lunes', 'regla ck_semana_estado_lunes'
        UNION ALL SELECT '006', 'restriccion', 'semanas_estado', 'ck_semana_estado_valido', 'regla ck_semana_estado_valido'
        UNION ALL SELECT '007', 'tabla', 'rendiciones', '', 'tabla rendiciones en InnoDB'
        UNION ALL SELECT '007', 'indice', 'rendiciones', 'uq_rendicion_cierre', 'clave uq_rendicion_cierre'
        UNION ALL SELECT '007', 'restriccion', 'rendiciones', 'fk_rendicion_cierre', 'clave foránea fk_rendicion_cierre'
        UNION ALL SELECT '007', 'restriccion', 'rendiciones', 'ck_rendicion_montos_no_negativos', 'regla ck_rendicion_montos_no_negativos'
        UNION ALL SELECT '007', 'restriccion', 'rendiciones', 'ck_rendicion_estado', 'regla ck_rendicion_estado'
        UNION ALL SELECT '008', 'tabla', 'asis_dispositivos', '', 'tabla asis_dispositivos en InnoDB'
        UNION ALL SELECT '008', 'tabla', 'asis_marcas', '', 'tabla asis_marcas en InnoDB'
        UNION ALL SELECT '008', 'tabla', 'asis_config', '', 'tabla asis_config en InnoDB'
        UNION ALL SELECT '008', 'indice', 'asis_dispositivos', 'uq_asis_dispositivos_token', 'clave uq_asis_dispositivos_token'
        UNION ALL SELECT '008', 'indice', 'asis_marcas', 'uq_asis_marcas_uuid', 'clave uq_asis_marcas_uuid'
        UNION ALL SELECT '008', 'restriccion', 'asis_marcas', 'fk_asis_marca_empleado', 'clave foránea fk_asis_marca_empleado'
        UNION ALL SELECT '008', 'restriccion', 'asis_marcas', 'fk_asis_marca_dispositivo', 'clave foránea fk_asis_marca_dispositivo'
        UNION ALL SELECT '008', 'restriccion', 'asis_marcas', 'ck_asis_marca_origen', 'regla ck_asis_marca_origen'
        UNION ALL SELECT '008', 'restriccion', 'asis_marcas', 'ck_asis_marca_anulacion', 'regla ck_asis_marca_anulacion'
        UNION ALL SELECT '008', 'columna', 'empleados', 'pin_hash', 'columna empleados.pin_hash'
        UNION ALL SELECT '008', 'indice', 'empleados', 'uq_empleados_pin', 'clave única empleados.uq_empleados_pin'
        UNION ALL SELECT '008', 'obligatoria', 'cierres_semanales', 'origen', 'cierres_semanales.origen NOT NULL'
        UNION ALL SELECT '008', 'columna', 'cierres_semanales', 'liquidado_en', 'columna cierres_semanales.liquidado_en'
        UNION ALL SELECT '008', 'restriccion', 'cierres_semanales', 'ck_cierre_origen', 'regla ck_cierre_origen'
      ) o
  ) e
  LEFT JOIN schema_migraciones m ON m.version = e.mig
 GROUP BY e.mig
 ORDER BY e.mig;

-- Triggers opcionales (0 o 4). Si hay triggers pero falta la tabla rendiciones, TODA carga falla: quitarlos con
-- db/opcionales/triggers_rendiciones.rollback.sql
SELECT COUNT(*) AS triggers_opcionales FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name LIKE 'tr_rendicion%';
