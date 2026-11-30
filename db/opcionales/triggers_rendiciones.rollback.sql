-- Quita los triggers opcionales de rendiciones (triggers_rendiciones.sql). Se puede ejecutar aunque no existan.

DROP TRIGGER IF EXISTS tr_rendicion_detalle_eliminado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_actualizado;
DROP TRIGGER IF EXISTS tr_rendicion_detalle_insertado;
DROP TRIGGER IF EXISTS tr_rendicion_cierre_actualizado;
