-- Repara semanas_estado y rendiciones cuando quedaron mal creadas (motor MyISAM, sin reglas ni clave foránea).
--
-- Con MyISAM no hay transacciones ni claves foráneas: un cierre de semana o una rendición podrían quedar guardados
-- a medias. Conserva los datos que haya. Se puede ejecutar más de una vez: cada paso se saltea si ya está hecho.
-- Respaldar la base antes. Verificar después con db/verificaciones/migraciones.sql.
-- Uso:  mysql --default-character-set=utf8mb4 NOMBRE_DE_LA_BASE < db/reparaciones/tablas_006_007.sql

-- ── 1. Motor InnoDB ──
SET @q := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'semanas_estado' AND engine <> 'InnoDB') > 0,
             'ALTER TABLE semanas_estado ENGINE = InnoDB', 'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @q := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'rendiciones' AND engine <> 'InnoDB') > 0,
             'ALTER TABLE rendiciones ENGINE = InnoDB', 'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 2. Reglas de semanas_estado (las de la migración 006) ──
SET @q := IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'semanas_estado' AND constraint_name = 'ck_semana_estado_lunes') = 0,
             'ALTER TABLE semanas_estado ADD CONSTRAINT ck_semana_estado_lunes CHECK (WEEKDAY(fecha_inicio) = 0)', 'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @q := IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'semanas_estado' AND constraint_name = 'ck_semana_estado_valido') = 0,
             'ALTER TABLE semanas_estado ADD CONSTRAINT ck_semana_estado_valido CHECK (
                (estado = ''cerrada'' AND cerrada_por IS NOT NULL AND cerrada_en IS NOT NULL
                   AND reabierta_por IS NULL AND reabierta_en IS NULL AND motivo_reapertura IS NULL)
                OR (estado = ''abierta'' AND (
                      (cerrada_por IS NULL AND cerrada_en IS NULL AND reabierta_por IS NULL AND reabierta_en IS NULL AND motivo_reapertura IS NULL)
                   OR (cerrada_por IS NOT NULL AND cerrada_en IS NOT NULL AND reabierta_por IS NOT NULL AND reabierta_en IS NOT NULL AND motivo_reapertura IS NOT NULL))))',
             'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 3. Clave foránea y reglas de rendiciones (las de la migración 007) ──
SET @q := IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'rendiciones' AND constraint_name = 'fk_rendicion_cierre') = 0,
             'ALTER TABLE rendiciones ADD CONSTRAINT fk_rendicion_cierre FOREIGN KEY (cierre_id) REFERENCES cierres_semanales (id)', 'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @q := IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'rendiciones' AND constraint_name = 'ck_rendicion_montos_no_negativos') = 0,
             'ALTER TABLE rendiciones ADD CONSTRAINT ck_rendicion_montos_no_negativos CHECK (efectivo_rendido >= 0 AND transferencias_verificadas >= 0)', 'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @q := IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'rendiciones' AND constraint_name = 'ck_rendicion_estado') = 0,
             'ALTER TABLE rendiciones ADD CONSTRAINT ck_rendicion_estado CHECK (
                (estado = ''pendiente'' AND conciliada_por IS NULL AND conciliada_en IS NULL)
                OR (estado = ''con_diferencia'' AND conciliada_por IS NULL AND conciliada_en IS NULL)
                OR (estado = ''conciliada'' AND conciliada_por IS NOT NULL AND conciliada_en IS NOT NULL))',
             'DO 0');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;
