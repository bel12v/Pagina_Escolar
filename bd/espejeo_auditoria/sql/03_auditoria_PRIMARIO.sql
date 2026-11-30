-- Herramienta de auditoria: bitacora + disparadores (ejecutar en el PRIMARIO)
USE cobach_bc;

CREATE TABLE IF NOT EXISTS bitacora_cambios (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  tabla_afectada VARCHAR(50) NOT NULL,
  operacion VARCHAR(10) NOT NULL,
  registro_id INT NULL,
  valor_anterior TEXT NULL,
  valor_nuevo TEXT NULL,
  usuario VARCHAR(128) NOT NULL,
  instante TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- calificaciones: INSERT / UPDATE / DELETE
DROP TRIGGER IF EXISTS trg_aud_calificaciones_ins;
CREATE TRIGGER trg_aud_calificaciones_ins AFTER INSERT ON calificaciones
FOR EACH ROW
  INSERT INTO bitacora_cambios (tabla_afectada, operacion, registro_id, valor_anterior, valor_nuevo, usuario)
  VALUES ('calificaciones', 'INSERT', NEW.id, NULL,
          JSON_OBJECT('alumno', NEW.alumno_id, 'materia', NEW.materia_id, 'unidad', NEW.unidad, 'calif', NEW.calificacion),
          USER());

DROP TRIGGER IF EXISTS trg_aud_calificaciones_upd;
CREATE TRIGGER trg_aud_calificaciones_upd AFTER UPDATE ON calificaciones
FOR EACH ROW
  INSERT INTO bitacora_cambios (tabla_afectada, operacion, registro_id, valor_anterior, valor_nuevo, usuario)
  VALUES ('calificaciones', 'UPDATE', NEW.id,
          JSON_OBJECT('alumno', OLD.alumno_id, 'materia', OLD.materia_id, 'unidad', OLD.unidad, 'calif', OLD.calificacion),
          JSON_OBJECT('alumno', NEW.alumno_id, 'materia', NEW.materia_id, 'unidad', NEW.unidad, 'calif', NEW.calificacion),
          USER());

DROP TRIGGER IF EXISTS trg_aud_calificaciones_del;
CREATE TRIGGER trg_aud_calificaciones_del AFTER DELETE ON calificaciones
FOR EACH ROW
  INSERT INTO bitacora_cambios (tabla_afectada, operacion, registro_id, valor_anterior, valor_nuevo, usuario)
  VALUES ('calificaciones', 'DELETE', OLD.id,
          JSON_OBJECT('alumno', OLD.alumno_id, 'materia', OLD.materia_id, 'unidad', OLD.unidad, 'calif', OLD.calificacion),
          NULL, USER());

-- usuarios: UPDATE (rol, estado y si cambio la contrasena; nunca se guarda el hash)
DROP TRIGGER IF EXISTS trg_aud_usuarios_upd;
CREATE TRIGGER trg_aud_usuarios_upd AFTER UPDATE ON usuarios
FOR EACH ROW
  INSERT INTO bitacora_cambios (tabla_afectada, operacion, registro_id, valor_anterior, valor_nuevo, usuario)
  VALUES ('usuarios', 'UPDATE', NEW.id,
          JSON_OBJECT('rol', OLD.rol, 'estado', OLD.estado),
          JSON_OBJECT('rol', NEW.rol, 'estado', NEW.estado, 'pwd_cambio', IF(OLD.password <> NEW.password, 'SI', 'NO')),
          USER());

-- reinscripciones: UPDATE (estado del pago y monto)
DROP TRIGGER IF EXISTS trg_aud_reinscripciones_upd;
CREATE TRIGGER trg_aud_reinscripciones_upd AFTER UPDATE ON reinscripciones
FOR EACH ROW
  INSERT INTO bitacora_cambios (tabla_afectada, operacion, registro_id, valor_anterior, valor_nuevo, usuario)
  VALUES ('reinscripciones', 'UPDATE', NEW.id,
          JSON_OBJECT('estado', OLD.estado, 'monto', OLD.monto),
          JSON_OBJECT('estado', NEW.estado, 'monto', NEW.monto),
          USER());
