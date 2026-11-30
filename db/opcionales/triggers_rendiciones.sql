-- Opcional · Defensa extra de las rendiciones contra cambios hechos directo en la base.
--
-- NO es necesario para que el sistema funcione: la aplicación ya detecta sola una conciliación vencida comparando
-- version_cierre con la versión actual del cierre (checklist de cierre de semana, pantalla de rendiciones y ver_cierre).
-- Estos triggers cubren un caso que la aplicación no puede ver: alguien edita importes de un cierre directo en la base
-- (por ejemplo desde phpMyAdmin) sin pasar por la aplicación. En ese caso la rendición vuelve a "pendiente".
--
-- Requiere haber aplicado la migración 007 y el permiso TRIGGER. En hosting compartido con registro binario puede fallar
-- con el error 1419 ("You do not have the SUPER privilege and binary logging is enabled"): no pasa nada, el sistema
-- funciona igual. Se puede ejecutar más de una vez. Para quitarlos: triggers_rendiciones.rollback.sql

DROP TRIGGER IF EXISTS tr_rendicion_cierre_actualizado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_insertado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_actualizado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_eliminado;

-- Cambia la liquidación (importes, % de comisión, semana, vigencia o versión): la conciliación deja de valer.
-- Un cambio solo del texto del nombre (renombrar una zona en Catálogos) no la afecta.
CREATE TRIGGER tr_rendicion_cierre_actualizado
AFTER UPDATE ON cierres_semanales
FOR EACH ROW
  UPDATE rendiciones
     SET estado = 'pendiente', conciliada_por = NULL, conciliada_en = NULL,
         motivo_conciliacion = NULL, version_cierre = -1, version = version + 1
   WHERE cierre_id = NEW.id
     AND (OLD.version <> NEW.version
          OR NOT (OLD.vigente <=> NEW.vigente)
          OR NOT (OLD.fecha_inicio <=> NEW.fecha_inicio)
          OR NOT (OLD.saldo_favor <=> NEW.saldo_favor)
          OR NOT (OLD.descuento_creditos <=> NEW.descuento_creditos)
          OR NOT (OLD.porcentaje_comision <=> NEW.porcentaje_comision));

CREATE TRIGGER tr_rendicion_detalle_insertado
AFTER INSERT ON detalles_diarios
FOR EACH ROW
  UPDATE rendiciones r
     SET r.estado = 'pendiente', r.conciliada_por = NULL, r.conciliada_en = NULL,
         r.motivo_conciliacion = NULL, r.version_cierre = -1, r.version = r.version + 1
   WHERE r.cierre_id = NEW.cierre_id;

CREATE TRIGGER tr_rendicion_detalle_actualizado
AFTER UPDATE ON detalles_diarios
FOR EACH ROW
  UPDATE rendiciones r
     SET r.estado = 'pendiente', r.conciliada_por = NULL, r.conciliada_en = NULL,
         r.motivo_conciliacion = NULL, r.version_cierre = -1, r.version = r.version + 1
   WHERE r.cierre_id = NEW.cierre_id;

CREATE TRIGGER tr_rendicion_detalle_eliminado
AFTER DELETE ON detalles_diarios
FOR EACH ROW
  UPDATE rendiciones r
     SET r.estado = 'pendiente', r.conciliada_por = NULL, r.conciliada_en = NULL,
         r.motivo_conciliacion = NULL, r.version_cierre = -1, r.version = r.version + 1
   WHERE r.cierre_id = OLD.cierre_id;
