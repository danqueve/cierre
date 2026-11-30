-- 003 · Catálogos de zonas (cobranzas) y de empleados (jornales).
-- Reemplazan las listas que estaban escritas en el código. Dar de baja es poner activo = 0:
-- nunca se borra un nombre que tiene cierres.

CREATE TABLE zonas (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre              VARCHAR(50)  NOT NULL,
  porcentaje_comision DECIMAL(5,2) NOT NULL DEFAULT 6.00,   -- se propone al cargar una cobranza de esta zona
  activo              TINYINT(1)   NOT NULL DEFAULT 1,
  orden               INT          NOT NULL DEFAULT 0,
  creado_en           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_zonas_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE empleados (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre            VARCHAR(50)   NOT NULL,
  valor_hora        DECIMAL(10,2) NULL,                      -- valor sugerido al cargar una liquidación
  es_administrativo TINYINT(1)    NOT NULL DEFAULT 0,
  activo            TINYINT(1)    NOT NULL DEFAULT 1,
  orden             INT           NOT NULL DEFAULT 0,
  creado_en         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_empleados_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Las listas que había en el código (cargar.php y cargar_horas.php)
INSERT INTO zonas (nombre, activo, orden) VALUES
  ('Zona Este', 1, 1), ('Zona Norte', 1, 2), ('Zona Sur', 1, 3), ('Zona Sgo', 1, 4),
  ('Leales', 1, 5), ('Catamarca', 1, 6), ('Tafi del Valle', 1, 7), ('Sureste', 1, 8),
  ('Zona 4a6', 0, 99);                                         -- nombre histórico: no se ofrece para cargar

INSERT INTO empleados (nombre, es_administrativo, activo, orden) VALUES
  ('Alejandro', 1, 1, 1), ('Lourdes', 1, 1, 2), ('Maxi', 1, 1, 3),
  ('Cristian', 0, 1, 4), ('Nahuel', 0, 1, 5), ('Carla', 0, 1, 6);

-- Cualquier otro nombre que ya figure en el historial se agrega como inactivo, para que todos tengan su fila.
-- (INSERT IGNORE: los que ya existen se saltean por la clave única.)
INSERT IGNORE INTO zonas (nombre, activo, orden)
  SELECT DISTINCT zona, 0, 99 FROM cierres_semanales WHERE IFNULL(valor_hora, 0) = 0;
INSERT IGNORE INTO empleados (nombre, activo, orden)
  SELECT DISTINCT zona, 0, 99 FROM cierres_semanales WHERE IFNULL(valor_hora, 0) > 0;

INSERT INTO schema_migraciones (version, nombre) VALUES ('003', 'catalogos');
