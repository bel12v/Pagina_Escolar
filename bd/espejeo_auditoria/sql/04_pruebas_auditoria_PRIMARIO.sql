-- Pruebas de la auditoria (el estado final de los datos queda igual que al inicio)
USE cobach_bc;
INSERT INTO calificaciones (alumno_id, materia_id, unidad, calificacion) VALUES (7, 1, 1, 8.50);
UPDATE calificaciones SET calificacion = 9.00 WHERE alumno_id = 7 AND materia_id = 1 AND unidad = 1;
DELETE FROM calificaciones WHERE alumno_id = 7 AND materia_id = 1 AND unidad = 1;
UPDATE usuarios SET estado = 'inactivo' WHERE id = 7;
UPDATE usuarios SET estado = 'vigente'  WHERE id = 7;
UPDATE reinscripciones SET estado = 'pagado'    WHERE id = 1;
UPDATE reinscripciones SET estado = 'pendiente' WHERE id = 1;
