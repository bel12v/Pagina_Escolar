-- =====================================================================
--  Migración 006 - Pagos de reinscripciones marcadas como pagadas antes del rediseño
--  Antes no se registraban pagos: las solicitudes 'pagado' no tenían fila en
--  reinscripciones_pagos y el detalle mostraba "Pagado: $0.00". Idempotente.
-- =====================================================================
INSERT INTO reinscripciones_pagos (reinscripcion_id, monto_pagado, fecha_pago, referencia, metodo_pago, estado_pago)
SELECT r.id, r.monto, DATE(COALESCE(r.fecha_pago, r.fecha_solicitud)), 'Registro previo al sistema', 'Efectivo', 'aplicado'
FROM reinscripciones r
WHERE r.estado = 'pagado'
  AND NOT EXISTS (SELECT 1 FROM reinscripciones_pagos p WHERE p.reinscripcion_id = r.id);
