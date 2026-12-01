-- =====================================================================
--  Migración 001 - Rediseño y correcciones (pagina_escolar, MariaDB 10.4+)
--  Es idempotente: se puede ejecutar más de una vez sin duplicar cambios.
--  Uso:  mysql -uroot -p pagina_escolar < bd/migraciones/001_rediseno.sql
-- =====================================================================

-- ---------- grupos: el grado no cabía ("6to Semestre" tiene 12 caracteres) ----------
ALTER TABLE grupos MODIFY grado VARCHAR(50) NULL;
UPDATE grupos SET grado = CONCAT(grado, 're') WHERE grado LIKE '%Semest';

-- ---------- materias: columna estado (antes se creaba desde PHP en cada carga) ----------
ALTER TABLE materias ADD COLUMN IF NOT EXISTS estado TINYINT(1) NOT NULL DEFAULT 1;

-- ---------- periodos de reinscripción: el monto vive en el periodo (una sola fuente) ----------
ALTER TABLE periodos_inscripcion
  ADD COLUMN IF NOT EXISTS monto DECIMAL(10,2) NOT NULL DEFAULT 850.00 AFTER fecha_fin,
  ADD COLUMN IF NOT EXISTS dias_vigencia_pago INT NOT NULL DEFAULT 15 AFTER monto;

-- ---------- oferta de materias del periodo: ligada a un grupo para poder inscribir ----------
ALTER TABLE materias_disponibles
  ADD COLUMN IF NOT EXISTS grupo_id INT NULL AFTER periodo_id;
ALTER TABLE materias_disponibles
  ADD CONSTRAINT fk_md_grupo FOREIGN KEY IF NOT EXISTS fk_md_grupo (grupo_id) REFERENCES grupos(id) ON DELETE SET NULL;

-- ---------- reinscripciones: folio del recibo, vigencia y datos del pago ----------
ALTER TABLE reinscripciones
  ADD COLUMN IF NOT EXISTS folio VARCHAR(20) NULL AFTER id,
  ADD COLUMN IF NOT EXISTS fecha_limite_pago DATE NULL AFTER fecha_solicitud,
  ADD COLUMN IF NOT EXISTS fecha_pago DATETIME NULL AFTER fecha_limite_pago,
  ADD COLUMN IF NOT EXISTS validado_por INT NULL AFTER fecha_pago;
UPDATE reinscripciones SET folio = CONCAT('RI-', YEAR(fecha_solicitud), '-', LPAD(id, 5, '0')) WHERE folio IS NULL;
UPDATE reinscripciones SET fecha_limite_pago = DATE_ADD(DATE(fecha_solicitud), INTERVAL 15 DAY) WHERE fecha_limite_pago IS NULL;
UPDATE reinscripciones SET fecha_pago = fecha_solicitud WHERE estado = 'pagado' AND fecha_pago IS NULL;
ALTER TABLE reinscripciones ADD UNIQUE INDEX IF NOT EXISTS uq_reinscripciones_folio (folio);
ALTER TABLE reinscripciones ADD UNIQUE INDEX IF NOT EXISTS uq_reinscripcion_alumno_periodo (alumno_id, periodo_id);
-- Al borrar un alumno se borran sus reinscripciones (antes bloqueaba el borrado con error 500)
ALTER TABLE reinscripciones DROP FOREIGN KEY IF EXISTS reinscripciones_ibfk_1;
ALTER TABLE reinscripciones ADD CONSTRAINT reinscripciones_ibfk_1 FOREIGN KEY (alumno_id) REFERENCES alumnos(id) ON DELETE CASCADE;
ALTER TABLE reinscripciones_pagos DROP FOREIGN KEY IF EXISTS reinscripciones_pagos_ibfk_1;
ALTER TABLE reinscripciones_pagos ADD CONSTRAINT reinscripciones_pagos_ibfk_1 FOREIGN KEY (reinscripcion_id) REFERENCES reinscripciones(id) ON DELETE CASCADE;
ALTER TABLE reinscripciones_pagos
  ADD COLUMN IF NOT EXISTS registrado_por INT NULL,
  ADD COLUMN IF NOT EXISTS fecha_registro TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

-- Cupo real = materias apartadas en reinscripciones no canceladas (antes se desfasaba)
UPDATE materias_disponibles md
SET cupo_actual = (
  SELECT COUNT(*) FROM reinscripciones_detalle rd
  JOIN reinscripciones r ON r.id = rd.reinscripcion_id
  WHERE rd.materia_disponible_id = md.id AND r.estado <> 'cancelado'
);

-- ---------- alumnos y maestros que se crearon sin su fila complementaria ----------
INSERT INTO alumnos (id, matricula, grado, grupo_id)
SELECT u.id, CONCAT('COB', YEAR(u.fecha_registro), LPAD(u.id, 4, '0')), '1er Semestre', NULL
FROM usuarios u LEFT JOIN alumnos a ON a.id = u.id
WHERE u.rol = 'alumno' AND a.id IS NULL;

INSERT INTO maestros (id, especialidad)
SELECT u.id, NULL
FROM usuarios u LEFT JOIN maestros m ON m.id = u.id
WHERE u.rol = 'docente' AND m.id IS NULL;

ALTER TABLE alumnos MODIFY grado VARCHAR(50) NULL DEFAULT '1er Semestre';
ALTER TABLE alumnos MODIFY grupo_id INT NULL DEFAULT NULL;
UPDATE alumnos a LEFT JOIN grupos g ON g.id = a.grupo_id SET a.grupo_id = NULL WHERE a.grupo_id IS NOT NULL AND g.id IS NULL;
ALTER TABLE alumnos ADD CONSTRAINT fk_alumnos_grupo FOREIGN KEY IF NOT EXISTS fk_alumnos_grupo (grupo_id) REFERENCES grupos(id) ON DELETE SET NULL;

-- ---------- calificaciones: escala 0 a 10 ----------
ALTER TABLE calificaciones ADD CONSTRAINT IF NOT EXISTS chk_calificacion_rango CHECK (calificacion BETWEEN 0 AND 10);

-- ---------- índices para las consultas frecuentes ----------
ALTER TABLE grupo_materias ADD INDEX IF NOT EXISTS idx_gm_grupo_materia (grupo_id, materia_id);
ALTER TABLE alumno_materias ADD UNIQUE INDEX IF NOT EXISTS uq_alumno_materia (alumno_id, materia_id);
