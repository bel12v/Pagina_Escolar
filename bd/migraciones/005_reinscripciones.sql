-- =====================================================================
--  Migración 005 - Reinscripciones (oferta, solicitudes y pagos)
--  Idempotente: se puede ejecutar más de una vez.
--  Uso:  mysql -uroot -p pagina_escolar < bd/migraciones/005_reinscripciones.sql
-- =====================================================================

-- Una misma materia no puede publicarse dos veces para el mismo grupo en el mismo periodo.
-- (Las filas antiguas sin grupo tienen grupo_id NULL y no chocan entre sí.)
ALTER TABLE materias_disponibles
  ADD UNIQUE INDEX IF NOT EXISTS uq_md_periodo_materia_grupo (periodo_id, materia_id, grupo_id);

-- Un alumno no puede apartar dos veces el mismo lugar de la oferta en una solicitud.
ALTER TABLE reinscripciones_detalle
  ADD UNIQUE INDEX IF NOT EXISTS uq_rd_reinscripcion_md (reinscripcion_id, materia_disponible_id);

-- Los cupos nunca pueden quedar negativos ni por encima del máximo.
ALTER TABLE materias_disponibles
  ADD CONSTRAINT IF NOT EXISTS chk_md_cupo CHECK (cupo_actual >= 0 AND cupo_maximo >= 1 AND cupo_actual <= cupo_maximo);

-- Índice para listar solicitudes por periodo y estado.
ALTER TABLE reinscripciones
  ADD INDEX IF NOT EXISTS idx_reinscripciones_periodo_estado (periodo_id, estado);
